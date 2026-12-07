<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserChangeRequest;
use App\Services\AuditLogger;
use App\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * TSP/RM User Management (WRD s8: Initiate request to add/disable/enable a user).
 * TSP Inputters raise requests; FMDQ Admin approves or rejects them.
 */
class TspUserController extends Controller
{
    private const NAME_REGEX = "/^(?=.*\p{L})[\p{L} .,'’-]+$/u";

    public function index(Request $request): JsonResponse
    {
        $me = $request->user();
        $institutionId = $me->institution_id;

        $users = User::where('institution_id', $institutionId)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'phone', 'access_level', 'status', 'last_login_at'])
            ->map(function (User $u) {
                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'phone' => $u->phone,
                    'access_level' => $u->access_level,
                    'role_label' => $u->roleLabel(),
                    'status' => $u->status,
                    'last_login_at' => $u->last_login_at,
                ];
            });

        $requests = UserChangeRequest::with('requester:id,name,institution_id', 'target:id,type,access_level,institution_id')
            ->where(function ($q) use ($institutionId) {
                $q->whereHas('target', function ($t) use ($institutionId) {
                    $t->where('institution_id', $institutionId);
                })->orWhereHas('requester', function ($r) use ($institutionId) {
                    $r->where('institution_id', $institutionId);
                });
            })
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(function (UserChangeRequest $r) {
                return [
                    'id' => $r->id,
                    'action' => $r->action,
                    'target_name' => $r->target_name,
                    'target_email' => $r->target_email,
                    'target_role' => optional($r->target)->roleLabel(),
                    'status' => $r->status,
                    'note' => $r->note,
                    'review_comment' => $r->review_comment,
                    'requester' => optional($r->requester)->name,
                    'created_at' => $r->created_at,
                    'reviewed_at' => $r->reviewed_at,
                ];
            });

        return successResponse('Users fetched.', ['users' => $users, 'requests' => $requests]);
    }

    public function store(Request $request, AuditLogger $audit, Notifier $notifier): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isInputter(), 403, 'Only an Inputter can raise user requests.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191', 'regex:' . self::NAME_REGEX],
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:30', 'not_regex:/[A-Za-z]/'],
            'access_level' => ['required', Rule::in([User::INPUTTER, User::AUTHORISER])],
        ], [
            'name.regex' => 'Name contains invalid characters.',
            'email.unique' => 'This email address already has an account.',
            'phone.not_regex' => 'The phone number must contain numbers alone.',
        ]);

        $user = User::create(array_merge($data, [
            'institution_id' => $me->institution_id,
            'type' => User::TYPE_TSP,
            'status' => User::STATUS_PENDING,
        ]));

        UserChangeRequest::create([
            'action' => 'create',
            'target_user_id' => $user->id,
            'target_name' => $user->name,
            'target_email' => $user->email,
            'requested_by' => $me->id,
        ]);

        $audit->log('tsp.user_create_requested', 'Requested ' . $user->roleLabel() . ' account for ' . $user->email, $user, [], $me, null, $me->institution_id);

        $notifier->send(
            $notifier->tspUsers($me->institution_id),
            'User addition request submitted',
            $me->name . ' requested a ' . $user->roleLabel() . ' account for ' . $user->name . ' (' . $user->email . '). Pending FMDQ Admin approval.',
            frontendUrl('/tsp/users')
        );
        $notifier->send(
            $notifier->admins(),
            'TSP/RM user request pending approval',
            optional($me->institution)->name . ' requested a ' . $user->roleLabel() . ' account for ' . $user->name . ' (' . $user->email . ').',
            frontendUrl('/admin/users')
        );

        return successResponse($user->name . ' was submitted for FMDQ Admin approval.');
    }

    public function toggleStatus(Request $request, User $user, AuditLogger $audit, Notifier $notifier): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isInputter(), 403, 'Only an Inputter can raise user requests.');
        abort_unless($user->institution_id === $me->institution_id && $user->isTsp(), 403);
        abort_if($user->id === $me->id, 422, 'You cannot disable your own account.');
        abort_if(
            UserChangeRequest::where('target_user_id', $user->id)->where('status', UserChangeRequest::PENDING)->exists(),
            422,
            'This user already has a change waiting for approval.'
        );

        $action = $user->status === User::STATUS_DISABLED ? 'enable' : 'disable';
        $data = $request->validate(['note' => [$action === 'disable' ? 'required' : 'nullable', 'string', 'max:1000']]);

        UserChangeRequest::create([
            'action' => $action,
            'target_user_id' => $user->id,
            'target_name' => $user->name,
            'target_email' => $user->email,
            'requested_by' => $me->id,
            'note' => $data['note'] ?? null,
        ]);

        $audit->log('tsp.user_status_requested', 'Requested ' . $action . ' for ' . $user->email, $user, ['note' => $data['note'] ?? null], $me, null, $me->institution_id);

        $notifier->send(
            $notifier->tspUsers($me->institution_id),
            'User status change requested',
            $me->name . ' requested to ' . $action . ' ' . $user->name . ' (' . $user->email . '). Pending FMDQ Admin approval.',
            frontendUrl('/tsp/users')
        );
        $notifier->send(
            $notifier->admins(),
            'TSP/RM user request pending approval',
            optional($me->institution)->name . ' requested to ' . $action . ' ' . $user->name . ' (' . $user->email . ').',
            frontendUrl('/admin/users')
        );

        return successResponse('Submitted for FMDQ Admin approval.');
    }
}
