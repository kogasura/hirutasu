<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\KitchenInviteRequest;
use App\Models\KitchenSignup;
use App\Models\Operator;
use App\Services\Ops\InvitationRefused;
use App\Services\Ops\KitchenInvitation;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/**
 * お店の招待と、招待の送り直し（店の「アカウントと招待」）。どちらも POST の後に一覧へ戻す（PRG）。
 * 断ったときの文は Service の文をそのまま出す（メールは文に入らない）。招待を断ったときは、エラーの見える「招待する」の節へ戻す。
 */
final class KitchenInvitationController extends Controller
{
    private const string INDEX_ROUTE = 'ops.kitchen_accounts.index';

    public function __construct(private readonly KitchenInvitation $invitation) {}

    public function store(#[CurrentUser('operator')] Operator $me, KitchenInviteRequest $request): RedirectResponse
    {
        try {
            $this->invitation->invite($request->email(), $request->kitchenName(), $me);
        } catch (InvitationRefused $e) {
            return redirect()->route(self::INDEX_ROUTE)
                ->withFragment(KitchenInviteRequest::SECTION_ID)
                ->withErrors(['invite_email' => $e->getMessage()])
                ->withInput($request->only(['invite_email', 'invite_name']));
        }

        return self::backToIndex('kitchen-invite', '招待を送りました');
    }

    /** 送り直すと行が替わるので、知らせは行の中でなく「招待中」の表の上に出す */
    public function resendInvite(#[CurrentUser('operator')] Operator $me, KitchenSignup $signup): RedirectResponse
    {
        // 自分で登録した行は、招待ではない
        abort_if($signup->invited_by_operator_id === null, 404);

        try {
            $this->invitation->resend($signup, $me);
        } catch (InvitationRefused $e) {
            return self::backToIndex('kitchen-invitations', $e->getMessage(), 'alert');
        }

        return self::backToIndex('kitchen-invitations', '招待を送り直しました');
    }

    /** 一覧へ戻し、for と同じ名前の所に知らせを出す */
    private static function backToIndex(string $for, string $text, string $tone = 'ok'): RedirectResponse
    {
        return redirect()->route(self::INDEX_ROUTE)->with('notice', [
            'for' => $for,
            'text' => $text,
            'tone' => $tone,
        ]);
    }
}
