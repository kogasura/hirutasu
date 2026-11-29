<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * throttle の middleware。回数を数えられないとき（cache が書けない）は 503 で断る（fail-closed）。
 * Laravel の ThrottleRequests は cache の例外をそのまま外へ出す（500 になる）。
 * bootstrap/app.php で throttle の名前をこのクラスに替えている。
 *
 * 数える所の例外だけを 503 にする。中の処理（controller）の例外はそのまま通す。
 * 中の処理が済んだ後（残りの回数のヘッダを付ける所）で数えが落ちたときは、
 * 済んだ処理の返事をそのまま返す（注文が通ったのに 503 と見せない）。
 */
final class FailClosedThrottleRequests extends ThrottleRequests
{
    /**
     * @param  Request  $request
     * @param  array<int, object>  $limits
     */
    protected function handleRequest($request, Closure $next, array $limits): Response
    {
        $passed = false;
        $response = null;

        try {
            return parent::handleRequest(
                $request,
                function (Request $request) use ($next, &$passed, &$response): Response {
                    $passed = true;
                    $response = $next($request);
                    assert($response instanceof Response);

                    return $response;
                },
                $limits,
            );
        } catch (Throwable $e) {
            if ($e instanceof ThrottleRequestsException || $e instanceof HttpResponseException) {
                // 上限を超えた（429・Limit::response() で決めた返事も）。そのまま外へ出す
                throw $e;
            }

            if (! $passed) {
                // 中の処理の前に数えられなかった。通さずに 503 で断る
                report($e);

                throw new HttpException(503, '回数を数えられないので断りました。', $e);
            }

            if (! $response instanceof Response) {
                // 中の処理の例外。手を付けずに外へ出す
                // （普段は controller の例外を Routing\Pipeline が先に返事に変えるので、ここには来ない）
                throw $e;
            }

            // 中の処理は済んだ。残りの回数のヘッダだけを付けずに返す
            report($e);

            return $response;
        }
    }
}
