<?php

namespace App\Support;

use App\Enums\ChatNotificationKind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The hours the admin's news space hears security news (`psm.alerts.news_hours`): vendor news with its patch replies,
 * and JPCERT/CC news. System alerts are never held. A message queued outside these hours waits until they open (see
 * SendChatNotification). Without `start` and `end` news goes out all day, on the selected `days` (0 = Sunday) in
 * `timezone`. An `end` at or before `start` ends the next day: the hours belong to the day they open on.
 */
final class NewsHours
{
    /**
     * @var list<ChatNotificationKind>
     */
    public const array KINDS = [ChatNotificationKind::SecurityNews, ChatNotificationKind::JpcertNews];

    public static function applies(ChatNotificationKind $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    /**
     * Whether news is held at any time of the week.
     */
    public static function isRestricted(): bool
    {
        return self::hours() !== null || count(self::days()) < 7;
    }

    /**
     * When the hours open at `$at` opened, or null while they are closed.
     */
    public static function openedAt(CarbonInterface $at): ?CarbonImmutable
    {
        $local = CarbonImmutable::instance($at)->setTimezone(self::timezone());

        foreach ([$local->startOfDay(), $local->subDay()->startOfDay()] as $day) {
            $window = self::window($day);

            if ($window !== null && $local->gte($window[0]) && $local->lt($window[1])) {
                return $window[0];
            }
        }

        return null;
    }

    /**
     * `$at` while the hours are open, otherwise when they open next.
     */
    public static function nextOpening(CarbonInterface $at): CarbonImmutable
    {
        $local = CarbonImmutable::instance($at)->setTimezone(self::timezone());

        if (self::openedAt($local) !== null) {
            return $local;
        }

        for ($offset = 0; $offset <= 7; $offset++) {
            $window = self::window($local->startOfDay()->addDays($offset));

            if ($window !== null && $window[0]->gt($local)) {
                return $window[0];
            }
        }

        return $local;
    }

    /**
     * Whether news is held now, or was until less than `$minutes` ago: news waiting that long is not stuck.
     */
    public static function heldWithin(int $minutes, ?CarbonInterface $at = null): bool
    {
        if (! self::isRestricted()) {
            return false;
        }

        $at ??= now();
        $openedAt = self::openedAt($at);

        return $openedAt === null || $openedAt->gt(CarbonImmutable::instance($at)->subMinutes($minutes));
    }

    /**
     * The hours that open on `$day` (a local midnight), or null when news is not sent that day.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private static function window(CarbonImmutable $day): ?array
    {
        if (! in_array($day->dayOfWeek, self::days(), true)) {
            return null;
        }

        $hours = self::hours();

        if ($hours === null) {
            return [$day, $day->addDay()];
        }

        $start = $day->setTimeFromTimeString($hours[0]);
        $end = $day->setTimeFromTimeString($hours[1]);

        return [$start, $end->lte($start) ? $end->addDay() : $end];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function hours(): ?array
    {
        $start = config('psm.alerts.news_hours.start');
        $end = config('psm.alerts.news_hours.end');

        return filled($start) && filled($end) && $start !== $end ? [(string) $start, (string) $end] : null;
    }

    /**
     * Every day when none is set, so a bad value never holds news for good.
     *
     * @return list<int>
     */
    private static function days(): array
    {
        $days = array_values(array_intersect(range(0, 6), array_map('intval', (array) config('psm.alerts.news_hours.days'))));

        return $days === [] ? range(0, 6) : $days;
    }

    private static function timezone(): string
    {
        return (string) (config('psm.alerts.news_hours.timezone') ?: config('app.timezone'));
    }
}
