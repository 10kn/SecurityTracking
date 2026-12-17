<?php

use App\Enums\ChatNotificationKind;
use App\Jobs\SendChatNotification;
use App\Models\ChatNotification;
use App\Support\NewsHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    fakeGoogleChat();
    config(['psm.alerts.news_hours' => ['start' => '08:00', 'end' => '18:00', 'days' => [1, 2, 3, 4, 5], 'timezone' => 'Asia/Ho_Chi_Minh']]);
});

/**
 * Runs the job as a queue worker does, with its releases faked.
 */
function workNewsJob(ChatNotification $notification): SendChatNotification
{
    $job = (new SendChatNotification($notification))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    return $job;
}

function newsMessage(ChatNotificationKind $kind = ChatNotificationKind::SecurityNews): ChatNotification
{
    return ChatNotification::factory()->forAdmin()->create(['kind' => $kind, 'dedupe_key' => 'news:'.fake()->unique()->sha1()]);
}

function vietnamTime(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, 'Asia/Ho_Chi_Minh');
}

it('holds news outside the news hours and queues it again for when they open, without a try', function (ChatNotificationKind $kind) {
    $this->travelTo(vietnamTime('2026-10-21 19:00'));
    Bus::fake([SendChatNotification::class]);
    $notification = newsMessage($kind);

    workNewsJob($notification)->assertNotReleased();

    Bus::assertDispatched(SendChatNotification::class, fn (SendChatNotification $job): bool => $job->notification->is($notification)
        && $job->delay->eq(vietnamTime('2026-10-22 08:00')));
    expect(chatRequestsTo('NEWS'))->toBeEmpty()
        ->and(chatRequestsTo('ADMIN'))->toBeEmpty()
        ->and($notification->refresh())->attempts->toBe(0)->sent_at->toBeNull()->failed_at->toBeNull();
})->with([
    'vendor security news' => [ChatNotificationKind::SecurityNews],
    'JPCERT/CC news' => [ChatNotificationKind::JpcertNews],
]);

it('sends news within the news hours', function () {
    $this->travelTo(vietnamTime('2026-10-21 10:00'));

    workNewsJob(newsMessage())->assertNotReleased();
    workNewsJob(newsMessage(ChatNotificationKind::JpcertNews))->assertNotReleased();

    expect(chatRequestsTo('NEWS'))->toHaveCount(1)
        ->and(chatRequestsTo('ADMIN'))->toHaveCount(1);
});

it('never holds system alerts', function () {
    $this->travelTo(vietnamTime('2026-10-21 23:00'));
    Bus::fake([SendChatNotification::class]);

    workNewsJob(ChatNotification::factory()->forAdmin()->create());

    expect(chatRequestsTo('ADMIN'))->toHaveCount(1);
    Bus::assertNotDispatched(SendChatNotification::class);
});

it('waits over the days without news and counts the retry deadline from when the hours open', function () {
    config(['psm.alerts.retry_hours' => 24]);
    $this->travelTo(vietnamTime('2026-10-23 19:00'));
    Bus::fake([SendChatNotification::class]);
    $notification = newsMessage();

    workNewsJob($notification);

    Bus::assertDispatched(SendChatNotification::class, fn (SendChatNotification $job): bool => $job->delay->eq(vietnamTime('2026-10-26 08:00')));
    expect(vietnamTime('2026-10-27 08:00')->eq((new SendChatNotification($notification))->retryUntil()))->toBeTrue()
        ->and(vietnamTime('2026-10-24 19:00')->eq((new SendChatNotification(ChatNotification::factory()->forAdmin()->create()))->retryUntil()))->toBeTrue();
});

it('ends hours that close before they open on the next day, on the day they open', function () {
    config(['psm.alerts.news_hours' => ['start' => '22:00', 'end' => '06:00', 'days' => [5], 'timezone' => 'Asia/Ho_Chi_Minh']]);

    expect(NewsHours::openedAt(vietnamTime('2026-10-24 01:00'))?->eq(vietnamTime('2026-10-23 22:00')))->toBeTrue()
        ->and(NewsHours::openedAt(vietnamTime('2026-10-24 07:00')))->toBeNull()
        ->and(NewsHours::openedAt(vietnamTime('2026-10-24 23:00')))->toBeNull()
        ->and(NewsHours::nextOpening(vietnamTime('2026-10-24 07:00'))->eq(vietnamTime('2026-10-30 22:00')))->toBeTrue();
});

it('sends news all day without news hours', function () {
    config(['psm.alerts.news_hours' => ['start' => null, 'end' => null, 'days' => [0, 1, 2, 3, 4, 5, 6], 'timezone' => 'Asia/Ho_Chi_Minh']]);
    $this->travelTo(vietnamTime('2026-10-25 23:00'));

    workNewsJob(newsMessage());

    expect(NewsHours::isRestricted())->toBeFalse()
        ->and(chatRequestsTo('NEWS'))->toHaveCount(1);
});

it('sends news held for the news hours right away when it runs without a queue worker', function () {
    $this->travelTo(vietnamTime('2026-10-21 19:00'));

    SendChatNotification::dispatchSync(newsMessage());

    expect(chatRequestsTo('NEWS'))->toHaveCount(1);
});
