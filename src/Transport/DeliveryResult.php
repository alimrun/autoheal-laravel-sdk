<?php

namespace AutoHeal\Laravel\Transport;

use DateTimeImmutable;
use DateTimeZone;

/**
 * What became of one batch. "Refused" means AutoHeal turned the key down (401 or 403), "rejected"
 * means it answered with any other error, and "unreachable" means no answer arrived in time.
 * "Quota exceeded" means AutoHeal refused the batch's exceptions, error logs or deployments because
 * the organization's monthly event quota is reached, until the reset time it gave. It is final, not
 * a failure: it starts no pause, and a retry would be refused again.
 */
final readonly class DeliveryResult
{
    public const QUOTA_EXCEEDED_CODE = 'telemetry_quota_exceeded_429';

    public function __construct(
        public DeliveryStatus $status,
        public ?int $httpStatus = null,
        public ?string $code = null,
        public int $accepted = 0,
        public int $duplicates = 0,
        public ?int $retryAfter = null,
        public int $refused = 0,
        public ?DateTimeImmutable $resetsAt = null,
    ) {
    }

    public static function accepted(int $httpStatus, int $accepted, int $duplicates): self
    {
        return new self(DeliveryStatus::ACCEPTED, $httpStatus, accepted: $accepted, duplicates: $duplicates);
    }

    public static function queued(int $events): self
    {
        return new self(DeliveryStatus::QUEUED, accepted: $events);
    }

    public static function refused(int $httpStatus, ?string $code): self
    {
        return new self(DeliveryStatus::REFUSED, $httpStatus, $code);
    }

    public static function rejected(int $httpStatus, ?string $code, ?int $retryAfter = null): self
    {
        return new self(DeliveryStatus::REJECTED, $httpStatus, $code, retryAfter: $retryAfter);
    }

    public static function quotaExceeded(
        DateTimeImmutable $resetsAt,
        int $refused,
        int $accepted = 0,
        int $duplicates = 0,
        int $httpStatus = 429,
    ): self {
        return new self(
            DeliveryStatus::QUOTA_EXCEEDED,
            $httpStatus,
            self::QUOTA_EXCEEDED_CODE,
            accepted: $accepted,
            duplicates: $duplicates,
            refused: $refused,
            resetsAt: $resetsAt,
        );
    }

    public static function unreachable(): self
    {
        return new self(DeliveryStatus::UNREACHABLE);
    }

    public static function paused(): self
    {
        return new self(DeliveryStatus::PAUSED);
    }

    public static function disabled(): self
    {
        return new self(DeliveryStatus::DISABLED);
    }

    public function failed(): bool
    {
        return in_array($this->status, [DeliveryStatus::REFUSED, DeliveryStatus::REJECTED, DeliveryStatus::UNREACHABLE], true);
    }

    public function describe(): string
    {
        return match ($this->status) {
            DeliveryStatus::ACCEPTED => $this->duplicates > 0
                ? 'AutoHeal already had this event and stored it once.'
                : 'AutoHeal accepted the event.',
            DeliveryStatus::QUEUED => 'The event was handed to the queue.',
            DeliveryStatus::REFUSED => $this->httpStatus === 403
                ? "AutoHeal refused the SDK key: its environment or organization cannot receive events right now ({$this->answer()})."
                : "AutoHeal refused the SDK key: it is unknown or revoked ({$this->answer()}).",
            DeliveryStatus::REJECTED => "AutoHeal rejected the event ({$this->answer()}).",
            DeliveryStatus::QUOTA_EXCEEDED => $this->describeQuota(),
            DeliveryStatus::UNREACHABLE => 'AutoHeal could not be reached at the configured endpoint.',
            DeliveryStatus::PAUSED => 'Sending is paused after a failed send. Try again in a minute.',
            DeliveryStatus::DISABLED => 'AutoHeal is not configured: set AUTOHEAL_KEY and AUTOHEAL_ENDPOINT.',
        };
    }

    private function describeQuota(): string
    {
        $events = $this->refused === 1 ? '1 event' : "{$this->refused} events";
        $resetsAt = $this->resetsAt?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i') . ' UTC';

        return "AutoHeal refused {$events}: the organization's monthly event quota is reached until {$resetsAt}. "
            . 'Until then the SDK holds back exceptions, error logs and deployments. Heartbeats and health checks are still accepted.';
    }

    private function answer(): string
    {
        return $this->code ?? "HTTP {$this->httpStatus}";
    }
}
