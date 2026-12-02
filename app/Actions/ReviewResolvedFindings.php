<?php

namespace App\Actions;

use App\Enums\FindingEventType;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An admin confirms ("Đã xem") that findings the team was alerted about closed by themselves, so the Overview stops
 * listing them under "Đã khắc phục". Only the findings the admin was shown are confirmed, and only those still closed
 * and not confirmed yet.
 *
 * Each finding comes with the version the admin saw: the id of its latest closing. A finding that opened and closed
 * again since is left as it is, so a page left open never confirms a fix the admin has not seen.
 */
class ReviewResolvedFindings
{
    /**
     * @param  array<int, int|null>  $versions  Finding id => the version the admin saw.
     * @return array{marked: int, changed: int}
     */
    public function handle(User $user, array $versions): array
    {
        return DB::transaction(function () use ($user, $versions): array {
            $findings = Finding::awaitingResolutionReview()
                ->whereKey(array_keys($versions))
                ->lockForUpdate()
                ->get();

            $current = FindingEvent::whereIn('finding_id', $findings->modelKeys())
                ->where('type', FindingEventType::Resolved)
                ->groupBy('finding_id')
                ->selectRaw('finding_id, max(id) as version')
                ->pluck('version', 'finding_id');

            [$unchanged, $changed] = $findings->partition(fn (Finding $finding): bool => (int) ($current[$finding->id] ?? 0) === (int) ($versions[$finding->id] ?? 0));

            $unchanged->each(function (Finding $finding) use ($user): void {
                $finding->update(['resolution_reviewed_at' => now(), 'resolution_reviewed_by' => $user->id]);
                $finding->events()->create(['type' => FindingEventType::ResolutionReviewed, 'data' => ['user_id' => $user->id, 'user' => $user->name]]);
            });

            return ['marked' => $unchanged->count(), 'changed' => $changed->count()];
        });
    }
}
