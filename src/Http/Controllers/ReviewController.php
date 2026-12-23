<?php

declare(strict_types=1);

namespace Countersign\Http\Controllers;

use Countersign\Countersign;
use Countersign\Exceptions\ReviewNotAllowed;
use Countersign\Models\ApprovalRequest;
use Countersign\Support\Actor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final readonly class ReviewController
{
    public function __construct(private Countersign $countersign, private Factory $views) {}

    public function index(Request $request): View
    {
        return $this->views->make('countersign::index', [
            'requests' => $this->countersign->waitingFor($this->user($request)),
            'canAudit' => $this->countersign->canAudit($this->user($request)),
        ]);
    }

    public function history(Request $request): View
    {
        abort_unless($this->countersign->canAudit($this->user($request)), 403);

        return $this->views->make('countersign::history', [
            'requests' => ApprovalRequest::query()->orderByDesc('id')->simplePaginate(50),
            'canAudit' => true,
        ]);
    }

    public function show(Request $request, string $approvalRequest): View
    {
        $user = $this->user($request);
        $approval = $this->find($approvalRequest, $user);

        return $this->views->make('countersign::show', [
            'approval' => $approval,
            'canSign' => $this->countersign->canSign($approval, $user),
            'canReject' => $this->countersign->canReject($approval, $user),
            'canWithdraw' => $this->canWithdraw($approval, $user),
            'canAudit' => $this->countersign->canAudit($user),
        ]);
    }

    public function approve(Request $request, string $approvalRequest): RedirectResponse
    {
        $input = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        $user = $this->user($request);

        return $this->decide($approvalRequest, $user, function (ApprovalRequest $approval) use ($user, $input): string {
            $this->countersign->approve($approval, $user, $input['note'] ?? null);

            return $approval->isPending() ? 'Signed. More signatures are needed before the action runs.' : 'Signed. The action is now approved.';
        });
    }

    public function reject(Request $request, string $approvalRequest): RedirectResponse
    {
        $input = $request->validate(
            ['reason' => ['required', 'string', 'max:2000']],
            ['reason.required' => 'Say why you are rejecting this. The agent and the requester will see it.'],
        );
        $user = $this->user($request);

        return $this->decide($approvalRequest, $user, function (ApprovalRequest $approval) use ($user, $input): string {
            $this->countersign->reject($approval, $user, $input['reason']);

            return 'Rejected. The action will not run.';
        });
    }

    public function withdraw(Request $request, string $approvalRequest): RedirectResponse
    {
        $user = $this->user($request);

        return $this->decide($approvalRequest, $user, function (ApprovalRequest $approval) use ($user): string {
            abort_unless($this->canWithdraw($approval, $user), 403);

            $this->countersign->cancel($approval, 'Withdrawn by the person who requested it.', $user);

            return 'Withdrawn. The action will not run.';
        });
    }

    /**
     * @param  callable(ApprovalRequest): string  $decision
     */
    private function decide(string $id, Authenticatable $user, callable $decision): RedirectResponse
    {
        $approval = $this->find($id, $user);

        try {
            $message = $decision($approval);
        } catch (ReviewNotAllowed $exception) {
            return back()->withErrors(['review' => $exception->getMessage()]);
        }

        return redirect()->route('countersign.show', $approval->id)->with('countersign.status', $message);
    }

    /**
     * Requests people may not see look the same as requests that do not exist.
     */
    private function find(string $id, Authenticatable $user): ApprovalRequest
    {
        $approval = ApprovalRequest::query()->with('entries')->find($id);

        abort_if($approval === null || ! $this->countersign->canView($approval, $user), 404);

        return $approval;
    }

    private function canWithdraw(ApprovalRequest $approval, Authenticatable $user): bool
    {
        return $approval->status->isOpen() && (Actor::from($user)?->is($approval->requester()) ?? false);
    }

    private function user(Request $request): Authenticatable
    {
        return $request->user() ?? abort(403);
    }
}
