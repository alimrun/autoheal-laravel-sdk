<?php

namespace AutoHeal\Laravel;

use DateTimeInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Holds back the events that count towards the organization's monthly quota after AutoHeal said
 * the quota is reached, until the reset time it gave. Heartbeats and health checks never count, so
 * they keep flowing and downtime detection keeps working. Unlike the circuit breaker this is not a
 * pause: nothing else stops. The hold is kept in the process and in the application cache, so every
 * request, job and command of the application sees it.
 */
final class QuotaHold
{
    public const CACHE_KEY = 'autoheal:quota_held_until';

    /** The event types that count towards the quota. */
    public const HELD_TYPES = ['exception', 'error_log', 'deployment'];

    /** A quota resets monthly, so a longer reset time can only be a mistake. */
    private const MAX_HOLD_SECONDS = 32 * 86400;

    private ?int $heldUntil = null;

    /** When the shared hold was last read, so an error storm reads the cache once a second at most. */
    private ?int $checkedAt = null;

    private bool $warning = false;

    public function __construct(private Container $container)
    {
    }

    /**
     * True while events of this type are held back.
     */
    public function holds(string $type): bool
    {
        return in_array($type, self::HELD_TYPES, true) && $this->heldUntil() !== null;
    }

    public function isActive(): bool
    {
        return $this->heldUntil() !== null;
    }

    /**
     * The Unix time the hold ends, or null when there is none.
     */
    public function heldUntil(): ?int
    {
        $now = Date::now()->getTimestamp();

        if ($this->heldUntil !== null && $this->heldUntil > $now) {
            return $this->heldUntil;
        }

        if ($this->checkedAt === $now) {
            return null;
        }

        $this->checkedAt = $now;
        $shared = $this->readShared();

        if ($shared !== null && $shared > $now) {
            return $this->heldUntil = $shared;
        }

        return null;
    }

    /**
     * Starts or renews the hold. It logs one warning, unless this process or another already held
     * counted events back.
     */
    public function start(DateTimeInterface $resetsAt, int $refused): void
    {
        $now = Date::now()->getTimestamp();
        $until = min($resetsAt->getTimestamp(), $now + self::MAX_HOLD_SECONDS);

        if ($until <= $now) {
            return;
        }

        $alreadyHeld = max($this->heldUntil ?? 0, $this->readShared() ?? 0) > $now;

        $this->heldUntil = $until;
        $this->checkedAt = $now;
        $this->writeShared($until, $until - $now);

        if (! $alreadyHeld) {
            $this->warn($until, $refused);
        }
    }

    /**
     * True while the hold writes its own warning, so the log capture can ignore it.
     */
    public function isWarning(): bool
    {
        return $this->warning;
    }

    private function warn(int $until, int $refused): void
    {
        $resetsAt = Date::createFromTimestamp($until)->utc()->format('Y-m-d\TH:i:s\Z');
        $this->warning = true;

        try {
            Log::warning(
                "AutoHeal is holding back exceptions, error logs and deployments until {$resetsAt}: the organization's monthly event quota is reached. Heartbeats and health checks are still sent.",
                ['refused' => $refused, 'resets_at' => $resetsAt],
            );
        } catch (Throwable) {
        } finally {
            $this->warning = false;
        }
    }

    private function readShared(): ?int
    {
        if (! $this->container->bound('cache')) {
            return null;
        }

        try {
            $heldUntil = $this->container->make('cache')->get(self::CACHE_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_numeric($heldUntil) ? (int) $heldUntil : null;
    }

    private function writeShared(int $heldUntil, int $seconds): void
    {
        if (! $this->container->bound('cache')) {
            return;
        }

        try {
            $this->container->make('cache')->put(self::CACHE_KEY, $heldUntil, $seconds);
        } catch (Throwable) {
        }
    }
}
