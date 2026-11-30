<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\SignupRequest;
use App\Jobs\ProcessKitchenSignup;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * 店の登録の入口（設計書 §11-4 の 1〜4・§6-2 K-1）。
 * 返事を先に返す。形が正しければ、いつも「メールを送りました」へ送る（メールの有無を返事に出さない）。
 * メールの有無を調べることとメールは、キュー（ProcessKitchenSignup）で後に回す。
 */
final class SignupController extends Controller
{
    /** メールごとの数えの名前（App\Support\RateLimits） */
    private const string EMAIL_LIMIT = 'signup_email';

    public function create(): View
    {
        return view('kitchen.signup');
    }

    public function store(SignupRequest $request): RedirectResponse
    {
        // 同意のチェックは FormRequest で確かめた。同意の時刻はここで決めてキューに渡す
        if ($this->countEmail($request)) {
            ProcessKitchenSignup::dispatch(
                $request->email(),
                config()->string('hirutasu.consent.kitchen_version'),
                CarbonImmutable::now(),
            );
        }

        return redirect()->route('public.kitchen.signup.sent');
    }

    public function sent(): View
    {
        return view('kitchen.signup-sent');
    }

    public function terms(): View
    {
        return view('kitchen.terms', ['version' => config()->string('hirutasu.consent.kitchen_version')]);
    }

    /**
     * メールごとの数え（signup_email）を 1 つ進める。上限の内なら true、超えていれば false（数えは進めない）。
     * 決まり（回数とキー）は RateLimits の名前の物をそのまま使う。超えても 429 にせず、呼ぶ側が黙って送らない。
     * cache に書けないときは 503 で断る（数えずに送ることはしない）。throttle の middleware（FailClosedThrottleRequests）とそろえる。
     */
    private function countEmail(SignupRequest $request): bool
    {
        $limiter = RateLimiter::limiter(self::EMAIL_LIMIT);
        $limit = $limiter === null ? null : $limiter($request);

        if (! $limit instanceof Limit || ! is_string($limit->key) || $limit->key === '') {
            throw new LogicException('signup_email の決まりが、キーのある 1 つの Limit ではありません。');
        }

        $key = self::EMAIL_LIMIT.':'.$limit->key;

        try {
            if (RateLimiter::tooManyAttempts($key, $limit->maxAttempts)) {
                return false;
            }

            RateLimiter::hit($key, $limit->decaySeconds);
        } catch (Throwable $e) {
            report($e);

            throw new HttpException(503, '回数を数えられないので断りました。', $e);
        }

        return true;
    }
}
