<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\KitchenInvitationController;
use Illuminate\Support\Facades\Route;

/*
| お店の招待の画面・招待・送り直し（店の一覧の「お店を招待」と「招待中」）。
| 運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| /kitchens/invite は、店の詳細（/kitchens/{kitchen}・id の数だけ）とぶつからない。
| {signup} は招待の行（kitchen_signups）の id。自分で登録した行は controller が 404。
| 送り直しのメソッドは resend と名付けない（routes/ops/operators.php の注記）。
*/
Route::controller(KitchenInvitationController::class)->whereNumber('signup')->group(function (): void {
    Route::get('/kitchens/invite', 'create')->name('kitchens.invite');
    Route::post('/kitchen-accounts/invitations', 'store')->name('kitchen_accounts.invitations.store');
    Route::post('/kitchen-accounts/invitations/{signup}/resend', 'resendInvite')->name('kitchen_accounts.invitations.resend');
});
