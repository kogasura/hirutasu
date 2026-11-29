<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\SetupRequest;
use App\Services\Kitchen\KitchenProfile;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * はじめの情報（設計書 §13-2・§11-4 の 6・K-4）。店名・発注の知らせの宛先・オーナーの氏名と電話。
 */
final class SetupController extends Controller
{
    public function show(KitchenContext $context): View
    {
        $kitchen = $context->kitchen();
        $account = $context->account();

        return view('kitchen.setup', [
            'name' => $kitchen->name,
            'notifyEmail' => $kitchen->notify_email,
            'ownerName' => $account->owner_name,
            'ownerPhone' => $account->owner_phone,
        ]);
    }

    public function store(SetupRequest $request, KitchenContext $context, KitchenProfile $profile): RedirectResponse
    {
        $profile->saveSetup(
            $context->account(),
            $request->shopName(),
            $request->notifyEmail(),
            $request->ownerName(),
            $request->ownerPhone(),
        );

        return redirect()->route('kitchen.home')->with('notice', [
            'for' => 'setup',
            'text' => 'はじめの情報を保存しました',
            'undo' => null,
            'tone' => 'ok',
        ]);
    }
}
