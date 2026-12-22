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
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * お店の招待の画面と、招待・招待の送り直し。どちらも POST の後に店の一覧へ戻す（PRG）。
 * 断ったときの文は Service の文をそのまま出す（メールは文に入らない）。招待を断ったときは、招待の画面へ入力を残して戻す。
 */
final class KitchenInvitationController extends Controller
{
    public function __construct(private readonly KitchenInvitation $invitation) {}

    public function create(): View
    {
        return view('ops.kitchens.invite');
    }

    public function store(#[CurrentUser('operator')] Operator $me, KitchenInviteRequest $request): RedirectResponse
    {
        try {
            $this->invitation->invite($request->email(), $request->kitchenName(), $me);
        } catch (InvitationRefused $e) {
            return redirect()->route('ops.kitchens.invite')
                ->withErrors(['invite_email' => $e->getMessage()])
                ->withInput($request->only(['invite_email', 'invite_name']));
        }

        return self::backToIndex('招待を送りました');
    }

    public function resendInvite(#[CurrentUser('operator')] Operator $me, KitchenSignup $signup): RedirectResponse
    {
        // 自分で登録した行は、招待ではない
        abort_if($signup->invited_by_operator_id === null, 404);

        try {
            $this->invitation->resend($signup, $me);
        } catch (InvitationRefused $e) {
            return self::backToIndex($e->getMessage(), 'alert');
        }

        return self::backToIndex('招待を送り直しました');
    }

    /** 店の一覧へ戻し、「招待中」の節の上に知らせを出す（送り直すと行が替わるので、行の中には出さない） */
    private static function backToIndex(string $text, string $tone = 'ok'): RedirectResponse
    {
        return redirect()->route('ops.kitchens.index')->with('notice', [
            'for' => 'kitchen-invitations',
            'text' => $text,
            'tone' => $tone,
        ]);
    }
}
