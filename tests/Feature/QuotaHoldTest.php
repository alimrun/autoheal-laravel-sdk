<?php

use AutoHeal\Laravel\Buffer;
use AutoHeal\Laravel\CircuitBreaker;
use AutoHeal\Laravel\Events\EventFactory;
use AutoHeal\Laravel\Facades\AutoHeal;
use AutoHeal\Laravel\Jobs\SendEvents;
use AutoHeal\Laravel\QuotaHold;
use AutoHeal\Laravel\Transport\DeliveryStatus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * @return list<string>
 */
function sentTypes(): array
{
    return array_column(sentEvents(), 'type');
}

it('declares quota support on every send', function () {
    acceptingAutoHeal();

    $this->artisan('autoheal:heartbeat', ['name' => 'scheduler']);
    $this->get('/autoheal/sample-exception');

    expect(sentBatches())->toBe(2);
    Http::assertSent(fn (Request $request): bool => $request->header('AutoHeal-Quota-Aware') === ['1']);
    Http::assertNotSent(fn (Request $request): bool => $request->header('AutoHeal-Quota-Aware') !== ['1']);
});

it('holds back exceptions until the reset, without a pause, and logs one warning', function () {
    $resetsAt = quotaReachedAutoHeal();
    Log::spy();

    $this->get('/autoheal/sample-exception')->assertStatus(500);
    $this->get('/autoheal/sample-exception')->assertStatus(500);
    AutoHeal::captureLog('error', 'Payment failed');
    AutoHeal::deployment('2026.11.26-1');
    AutoHeal::flush();

    expect(sentBatches())->toBe(1)
        ->and(app(CircuitBreaker::class)->isOpen())->toBeFalse()
        ->and(Cache::has('autoheal:paused_until'))->toBeFalse()
        ->and(Cache::get('autoheal:quota_held_until'))->toBe($resetsAt->getTimestamp());

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'holding back exceptions, error logs and deployments until ' . $resetsAt->utc()->format('Y-m-d\TH:i:s\Z'))
        && str_contains($message, 'monthly event quota is reached')
        && $context['refused'] === 1);
});

it('logs one warning however many quota answers arrive during a hold', function () {
    quotaReachedAutoHeal();
    Log::spy();
    $exception = app(EventFactory::class)->exception(new RuntimeException('queued before the hold'));

    $first = AutoHeal::sendNow([$exception]);
    $second = AutoHeal::sendNow([$exception]);

    expect($first->status)->toBe(DeliveryStatus::QUOTA_EXCEEDED)
        ->and($second->status)->toBe(DeliveryStatus::QUOTA_EXCEEDED)
        ->and($first->refused)->toBe(1);
    Log::shouldHaveReceived('warning')->once();
});

it('counts a held-back exception as dropped and still sends heartbeats and health checks', function () {
    quotaReachedAutoHeal();
    $this->get('/autoheal/sample-exception');

    report(new RuntimeException('during the hold'));

    expect(app(Buffer::class)->events())->toBe([])
        ->and(app(Buffer::class)->dropped())->toBe(1);

    AutoHeal::heartbeat('nightly-import');
    AutoHeal::healthCheck('database', 'up');
    AutoHeal::flush();

    expect(sentBatches())->toBe(2)
        ->and(array_column(Http::recorded()[1][0]->data()['events'], 'type'))->toBe(['heartbeat', 'health_check'])
        ->and(Http::recorded()[1][0]->data()['events'][1]['context']['sdk'])->toBe(['dropped_events' => 1]);
});

it('sends the heartbeat and health commands at once during a hold', function () {
    quotaReachedAutoHeal();
    $this->get('/autoheal/sample-exception');

    $this->artisan('autoheal:heartbeat', ['name' => 'scheduler', '--every' => '60'])
        ->expectsOutputToContain('AutoHeal accepted the event')
        ->assertExitCode(0);
    $this->artisan('autoheal:health', ['name' => 'database', 'status' => 'up'])
        ->expectsOutputToContain('AutoHeal accepted the event')
        ->assertExitCode(0);

    expect(sentTypes())->toBe(['exception', 'heartbeat', 'health_check']);
});

it('shares the hold with other processes through the application cache', function () {
    $resetsAt = quotaReachedAutoHeal();

    $this->get('/autoheal/sample-exception');

    $otherProcess = new QuotaHold(app());

    expect($otherProcess->isActive())->toBeTrue()
        ->and($otherProcess->heldUntil())->toBe($resetsAt->getTimestamp())
        ->and((new Buffer($otherProcess))->holdsBack('exception'))->toBeTrue()
        ->and((new Buffer($otherProcess))->holdsBack('error_log'))->toBeTrue()
        ->and((new Buffer($otherProcess))->holdsBack('deployment'))->toBeTrue()
        ->and((new Buffer($otherProcess))->holdsBack('heartbeat'))->toBeFalse()
        ->and((new Buffer($otherProcess))->holdsBack('health_check'))->toBeFalse();

    $this->travelTo($resetsAt->addSecond());

    expect((new QuotaHold(app()))->isActive())->toBeFalse();
});

it('sends exceptions again once the quota resets', function () {
    $resetsAt = quotaReachedAutoHeal();
    $this->get('/autoheal/sample-exception');
    $this->get('/autoheal/sample-exception');

    expect(sentBatches())->toBe(1);

    $this->travelTo($resetsAt->addSecond());
    $this->get('/autoheal/sample-exception');

    expect(sentTypes())->toBe(['exception', 'exception']);
});

it('does not retry a queued batch the quota refused', function () {
    quotaReachedAutoHeal();
    $job = (new SendEvents([app(EventFactory::class)->exception(new RuntimeException('queued'))]))->withFakeQueueInteractions();

    $job->handle(app(\AutoHeal\Laravel\AutoHeal::class));

    $job->assertNotReleased();
    $job->assertNotFailed();
    expect(app(QuotaHold::class)->isActive())->toBeTrue()
        ->and(app(CircuitBreaker::class)->isOpen())->toBeFalse();
});

it('explains the quota in the test command, and fails since the test event was not stored', function () {
    $resetsAt = quotaReachedAutoHeal();

    $this->withoutMockingConsoleOutput();

    $exitCode = Artisan::call('autoheal:test');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain("the organization's monthly event quota is reached until " . $resetsAt->utc()->format('Y-m-d H:i') . ' UTC')
        ->and($output)->toContain('Heartbeats and health checks are still accepted')
        ->and(app(QuotaHold::class)->isActive())->toBeFalse();
});

it('explains the quota when a deployment is refused, without failing the pipeline', function () {
    quotaReachedAutoHeal();

    $this->artisan('autoheal:deploy', ['release' => '2026.11.26-1'])
        ->expectsOutputToContain('AutoHeal refused 1 event: the organization\'s monthly event quota is reached')
        ->assertExitCode(0);
});

it('treats an accepted answer that reports refused events as a success', function () {
    Http::fake(['*' => Http::response([
        'identical_code' => 'telemetry_accepted_202',
        'message' => 'Accepted.',
        'content' => [
            'accepted' => 0,
            'duplicates' => 0,
            'refused' => 4,
            'quota' => ['limit' => 10000, 'used' => 10000, 'resets_at' => '2026-12-01T00:00:00+00:00'],
        ],
        'errors' => [],
    ], 202)]);
    Log::spy();

    $result = AutoHeal::sendNow([app(EventFactory::class)->exception(new RuntimeException('old server answer'))]);

    expect($result->status)->toBe(DeliveryStatus::ACCEPTED)
        ->and($result->failed())->toBeFalse()
        ->and(app(QuotaHold::class)->isActive())->toBeFalse()
        ->and(app(CircuitBreaker::class)->isOpen())->toBeFalse();
    Log::shouldNotHaveReceived('warning');
});

it('falls back to Retry-After when the answer has no reset time', function () {
    Http::fake(['*' => Http::response([
        'identical_code' => 'telemetry_quota_exceeded_429',
        'message' => 'The monthly event quota is reached.',
        'content' => ['accepted' => 0, 'duplicates' => 0, 'refused' => 1, 'quota' => null],
        'errors' => [],
    ], 429, ['Retry-After' => '3600'])]);

    $result = AutoHeal::sendNow([app(EventFactory::class)->exception(new RuntimeException('no reset time'))]);

    expect($result->status)->toBe(DeliveryStatus::QUOTA_EXCEEDED)
        ->and(app(QuotaHold::class)->heldUntil())->toBe(now()->getTimestamp() + 3600)
        ->and(app(CircuitBreaker::class)->isOpen())->toBeFalse();
});

it('does not capture its own warning', function () {
    $this->bootWithAutoHeal(['log_level' => 'debug']);
    quotaReachedAutoHeal();

    $this->get('/autoheal/sample-exception');

    expect(app(Buffer::class)->events())->toBe([])
        ->and(app(Buffer::class)->dropped())->toBe(0);
});
