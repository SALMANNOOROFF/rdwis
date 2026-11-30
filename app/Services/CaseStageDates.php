<?php

namespace App\Services;

use Carbon\Carbon;

/**
 * The three stage moments per case, ready for a list view.
 *
 * Every accessor takes the case's own date as a fallback, so a case that has
 * never moved still shows something sensible instead of a dash.
 */
class CaseStageDates
{
    /** @param array<string, array{received_at: ?Carbon, sent_at: ?Carbon, closed_at: ?Carbon}> $map */
    public function __construct(protected array $map = [])
    {
    }

    /**
     * Pending Action tab: when the case reached the person looking at it.
     */
    public function received($caseId, $fallback = null): ?Carbon
    {
        return $this->pick($caseId, ['received_at', 'closed_at'], $fallback);
    }

    /**
     * Open tab: when this person sent the case on. Falls back to the last
     * movement, which is where the case stands now.
     */
    public function sent($caseId, $fallback = null): ?Carbon
    {
        return $this->pick($caseId, ['sent_at', 'closed_at'], $fallback);
    }

    /**
     * Close tab: the final action on the case.
     */
    public function closed($caseId, $fallback = null): ?Carbon
    {
        return $this->pick($caseId, ['closed_at'], $fallback);
    }

    /**
     * True when the case has a real movement behind the date, so a view can
     * label it ("Received"/"Sent") rather than just printing the case date.
     */
    public function hasTrail($caseId): bool
    {
        return isset($this->map[(string) $caseId]);
    }

    protected function pick($caseId, array $keys, $fallback): ?Carbon
    {
        $slot = $this->map[(string) $caseId] ?? null;

        if ($slot) {
            foreach ($keys as $k) {
                if (!empty($slot[$k])) {
                    return $slot[$k];
                }
            }
        }

        if ($fallback instanceof Carbon) {
            return $fallback;
        }

        if (!empty($fallback)) {
            try {
                return Carbon::parse($fallback);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}
