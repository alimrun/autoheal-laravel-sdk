<?php

namespace AutoHeal\Laravel\Transport;

use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends a batch in one POST. Every send declares quota support, so AutoHeal answers a quota refusal
 * with telemetry_quota_exceeded_429 instead of a 202 that would hide it.
 */
final class HttpTransport implements Transport
{
    public const QUOTA_AWARE_HEADER = 'AutoHeal-Quota-Aware';

    public const CONNECT_TIMEOUT_SECONDS = 1;

    public const TIMEOUT_SECONDS = 2;

    public function __construct(private Repository $config)
    {
    }

    public function send(array $events): DeliveryResult
    {
        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->withToken((string) $this->config->get('autoheal.key'))
                ->withUserAgent('autoheal-laravel-sdk')
                ->withHeaders([self::QUOTA_AWARE_HEADER => '1'])
                ->post($this->eventsUrl(), ['events' => $events]);
        } catch (Throwable) {
            return DeliveryResult::unreachable();
        }

        return $this->resultFor($response);
    }

    private function eventsUrl(): string
    {
        return rtrim((string) $this->config->get('autoheal.endpoint'), '/') . '/telemetry/events';
    }

    private function resultFor(Response $response): DeliveryResult
    {
        $status = $response->status();
        $code = $this->identicalCode($response);

        if ($response->successful()) {
            return DeliveryResult::accepted(
                $status,
                (int) $this->contentValue($response, 'accepted'),
                (int) $this->contentValue($response, 'duplicates'),
            );
        }

        if ($status === 401 || $status === 403) {
            return DeliveryResult::refused($status, $code);
        }

        $retryAfter = $response->header('Retry-After');
        $retryAfter = is_numeric($retryAfter) ? (int) $retryAfter : null;

        if ($code === DeliveryResult::QUOTA_EXCEEDED_CODE) {
            $resetsAt = $this->resetsAt($response, $retryAfter);

            if ($resetsAt !== null) {
                return DeliveryResult::quotaExceeded(
                    $resetsAt,
                    (int) $this->contentValue($response, 'refused'),
                    (int) $this->contentValue($response, 'accepted'),
                    (int) $this->contentValue($response, 'duplicates'),
                    $status,
                );
            }
        }

        return DeliveryResult::rejected($status, $code, $retryAfter);
    }

    /**
     * The quota's reset time, or failing that the wait AutoHeal asked for. Without either the
     * answer is treated as any other rejection.
     */
    private function resetsAt(Response $response, ?int $retryAfter): ?DateTimeImmutable
    {
        $quota = $this->contentValue($response, 'quota');
        $resetsAt = is_array($quota) ? ($quota['resets_at'] ?? null) : null;

        if (is_string($resetsAt) && $resetsAt !== '') {
            try {
                return new DateTimeImmutable($resetsAt);
            } catch (Throwable) {
            }
        }

        return $retryAfter !== null && $retryAfter > 0
            ? DateTimeImmutable::createFromInterface(Date::now()->addSeconds($retryAfter))
            : null;
    }

    private function identicalCode(Response $response): ?string
    {
        $body = $this->decodedBody($response);
        $code = $body['identical_code'] ?? null;

        return is_string($code) ? $code : null;
    }

    private function contentValue(Response $response, string $key): mixed
    {
        $content = $this->decodedBody($response)['content'] ?? null;

        return is_array($content) ? ($content[$key] ?? 0) : 0;
    }

    /**
     * @return array<mixed>
     */
    private function decodedBody(Response $response): array
    {
        $decoded = json_decode($response->body(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
