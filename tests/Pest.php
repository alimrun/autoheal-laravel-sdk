<?php

use AutoHeal\Laravel\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Opis\JsonSchema\Validator;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

function acceptingAutoHeal(): void
{
    Http::fake(['*' => Http::response([
        'identical_code' => 'telemetry_accepted_202',
        'message' => 'Accepted.',
        'content' => ['accepted' => 1, 'duplicates' => 0],
        'errors' => [],
    ], 202)]);
}

function refusingAutoHeal(int $status = 401): void
{
    $code = $status === 401 ? 'sdk_key_unauthenticated_401' : 'sdk_key_unavailable_403';

    Http::fake(['*' => Http::response([
        'identical_code' => $code,
        'message' => 'Refused.',
        'content' => null,
        'errors' => [],
    ], $status)]);
}

/**
 * Answers as AutoHeal does for an organization over its monthly quota: exceptions, error logs and
 * deployments are refused with telemetry_quota_exceeded_429, heartbeats and health checks are
 * accepted. Returns the reset time it gives.
 */
function quotaReachedAutoHeal(int $days = 5): CarbonImmutable
{
    $resetsAt = Date::now()->toImmutable()->addDays($days)->startOfSecond();

    Http::fake(['*' => function (Request $request) use ($resetsAt) {
        $types = array_column($request->data()['events'] ?? [], 'type');
        $refused = count(array_intersect($types, ['exception', 'error_log', 'deployment']));
        $accepted = count($types) - $refused;

        if ($refused === 0) {
            return Http::response([
                'identical_code' => 'telemetry_accepted_202',
                'message' => 'Accepted.',
                'content' => ['accepted' => $accepted, 'duplicates' => 0, 'refused' => 0, 'quota' => null],
                'errors' => [],
            ], 202);
        }

        return Http::response([
            'identical_code' => 'telemetry_quota_exceeded_429',
            'message' => 'The monthly event quota is reached.',
            'content' => [
                'accepted' => $accepted,
                'duplicates' => 0,
                'refused' => $refused,
                'quota' => ['limit' => 10000, 'used' => 10000, 'resets_at' => $resetsAt->utc()->format('Y-m-d\TH:i:sP')],
            ],
            'errors' => [],
        ], 429, ['Retry-After' => (string) (int) Date::now()->diffInSeconds($resetsAt, true)]);
    }]);

    return $resetsAt;
}

/**
 * @return list<array<string, mixed>>
 */
function sentEvents(): array
{
    return Http::recorded()
        ->flatMap(fn (array $exchange): array => $exchange[0]->data()['events'] ?? [])
        ->values()
        ->all();
}

function sentBatches(): int
{
    return Http::recorded()->count();
}

/**
 * Validates against the platform's published contract, and the limits the schema states in prose.
 *
 * @param  array<string, mixed>  $event
 */
function expectValidEvent(array $event): void
{
    static $schema = null;
    $schema ??= json_decode((string) file_get_contents(__DIR__ . '/Fixtures/telemetry-event.schema.json'));

    $result = (new Validator())->validate(json_decode((string) json_encode($event)), $schema);

    expect($result->isValid())->toBeTrue((string) json_encode($result->error()?->info()))
        ->and(strlen((string) json_encode($event)))->toBeLessThanOrEqual(64 * 1024)
        ->and(depthOf($event['context'] ?? []))->toBeLessThanOrEqual(8)
        ->and(depthOf($event['body'] ?? []))->toBeLessThanOrEqual(8)
        ->and(longestString($event['context'] ?? []))->toBeLessThanOrEqual(8 * 1024);
}

function depthOf(mixed $value): int
{
    if (! is_array($value) || $value === []) {
        return 0;
    }

    return 1 + max(array_map('depthOf', $value));
}

function longestString(mixed $value): int
{
    if (is_string($value)) {
        return strlen($value);
    }

    if (! is_array($value) || $value === []) {
        return 0;
    }

    return max(array_map('longestString', $value));
}

function authorizationOf(Request $request): string
{
    return $request->header('Authorization')[0] ?? '';
}
