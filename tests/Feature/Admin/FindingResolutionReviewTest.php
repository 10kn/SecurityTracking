<?php

use App\Enums\FindingEventType;
use App\Enums\FindingRule;
use App\Enums\Severity;
use App\Models\Deployment;
use App\Models\Finding;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

beforeEach(function () {
    $this->travelTo('2026-12-02 10:00:00');
    $this->commerce = Team::factory()->create(['name' => 'Commerce']);
    $this->deployment = Deployment::factory()->for(Service::factory()->for(Project::factory()->for($this->commerce))->state(['name' => 'shop-api']))->create();
});

/**
 * A finding the team was alerted about that closed by itself, with its closing recorded as SyncFindings does.
 *
 * @param  array<string, mixed>|null  $resolution
 */
function fixedFinding(Deployment $deployment, array $attributes = [], ?array $resolution = null): Finding
{
    $finding = Finding::factory()->for($deployment)->notified()->resolved()->create($attributes);
    $finding->events()->create(['type' => FindingEventType::Resolved, 'data' => $resolution]);

    return $finding;
}

/**
 * What the Overview sends for these findings: each with the closing it shows.
 *
 * @return list<array{id: int, version: int|null}>
 */
function shownFixedFindings(Finding ...$findings): array
{
    return array_map(fn (Finding $finding): array => [
        'id' => $finding->id,
        'version' => $finding->events()->where('type', FindingEventType::Resolved)->max('id'),
    ], $findings);
}

it('lists on the overview the alerted findings that closed by themselves, the latest first, with what runs now', function () {
    actingAsAdmin();
    $upgraded = fixedFinding($this->deployment, [
        'rule' => FindingRule::DependencyVulnerable,
        'severity' => Severity::Critical,
        'title' => 'lodash có lỗ hổng',
        'resolved_at' => '2026-12-02 08:00:00',
    ], ['from' => '4.17.20', 'to' => '4.17.21']);
    $removed = fixedFinding($this->deployment, [
        'rule' => FindingRule::DependencyVulnerable,
        'title' => 'axios có lỗ hổng',
        'resolved_at' => '2026-12-01 08:00:00',
    ], ['from' => '0.21.0', 'to' => null]);
    Finding::factory()->for($this->deployment)->resolved()->create(['title' => 'Chưa từng cảnh báo']);
    fixedFinding($this->deployment, ['title' => 'Đã xác nhận', 'resolution_reviewed_at' => now()]);
    Finding::factory()->for($this->deployment)->notified()->create(['title' => 'Đang mở']);

    get('/admin')->assertInertia(fn (Assert $page) => $page
        ->where('fixed.count', 2)
        ->has('fixed.items', 2)
        ->where('fixed.items.0.id', $upgraded->id)
        ->where('fixed.items.0.version', $upgraded->events()->where('type', FindingEventType::Resolved)->value('id'))
        ->where('fixed.items.0.severity.value', 'critical')
        ->where('fixed.items.0.service', 'shop-api')
        ->where('fixed.items.0.team', 'Commerce')
        ->where('fixed.items.0.change', '4.17.20 → 4.17.21')
        ->where('fixed.items.1.id', $removed->id)
        ->where('fixed.items.1.change', 'Không còn trong lockfile'));
});

it('confirms only the picked findings still waiting, records who did, and drops them from the overview', function () {
    $admin = actingAsAdmin();
    $picked = fixedFinding($this->deployment);
    $notPicked = fixedFinding($this->deployment);
    $open = Finding::factory()->for($this->deployment)->notified()->create();

    post('/admin/findings/resolution-reviews', ['findings' => [...shownFixedFindings($picked), ['id' => $open->id, 'version' => null]]])
        ->assertRedirect('/admin')
        ->assertInertiaFlash('toast.message', 'Đã xác nhận 1 finding đã khắc phục.');

    expect($picked->refresh())
        ->resolution_reviewed_at->toDateTimeString()->toBe('2026-12-02 10:00:00')
        ->resolution_reviewed_by->toBe($admin->id)
        ->and($picked->events()->where('type', FindingEventType::ResolutionReviewed)->sole()->data)->toEqual(['user_id' => $admin->id, 'user' => $admin->name])
        ->and($notPicked->refresh()->resolution_reviewed_at)->toBeNull()
        ->and($open->refresh()->resolution_reviewed_at)->toBeNull();

    get('/admin')->assertInertia(fn (Assert $page) => $page->where('fixed.count', 1)->where('fixed.items.0.id', $notPicked->id));
});

it('does not confirm a finding that opened and closed again since the page was loaded', function () {
    actingAsAdmin();
    $finding = fixedFinding($this->deployment);
    $shown = shownFixedFindings($finding);
    $finding->events()->create(['type' => FindingEventType::Opened, 'data' => ['reopened' => true]]);
    $finding->events()->create(['type' => FindingEventType::Resolved]);

    post('/admin/findings/resolution-reviews', ['findings' => $shown])
        ->assertInertiaFlash('toast.type', 'error')
        ->assertInertiaFlash('toast.description', '1 finding đã mở lại rồi đóng lại từ lúc mở trang nên chưa được xác nhận. Xem lại rồi xác nhận.');

    expect($finding->refresh()->resolution_reviewed_at)->toBeNull();
});

it('asks which findings to confirm', function () {
    actingAsAdmin();

    post('/admin/findings/resolution-reviews', [])->assertSessionHasErrors('findings');
});

it('is only for admins', function () {
    $finding = fixedFinding($this->deployment);

    post('/admin/findings/resolution-reviews', ['findings' => shownFixedFindings($finding)])->assertRedirect('/admin/login');

    actingAs(User::factory()->create());

    post('/admin/findings/resolution-reviews', ['findings' => shownFixedFindings($finding)]);
    expect($finding->refresh()->resolution_reviewed_at)->toBeNull();
});
