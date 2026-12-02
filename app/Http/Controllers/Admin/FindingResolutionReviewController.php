<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ReviewResolvedFindings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReviewResolvedFindingsRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class FindingResolutionReviewController extends Controller
{
    /**
     * Confirms the fixed findings the Overview listed ("Đã xem"), then goes back to it.
     */
    public function store(ReviewResolvedFindingsRequest $request, ReviewResolvedFindings $reviewResolvedFindings): RedirectResponse
    {
        ['marked' => $marked, 'changed' => $changed] = $reviewResolvedFindings->handle($request->user(), $request->findingVersions());

        $description = $changed === 0 ? null : __(':count finding đã mở lại rồi đóng lại từ lúc mở trang nên chưa được xác nhận. Xem lại rồi xác nhận.', ['count' => $changed]);

        Inertia::flash('toast', array_filter([
            'type' => $marked === 0 && $changed > 0 ? 'error' : 'success',
            'message' => __('Đã xác nhận :count finding đã khắc phục.', ['count' => $marked]),
            'description' => $description,
        ]));

        return redirect()->route('admin.home');
    }
}
