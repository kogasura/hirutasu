<?php

declare(strict_types=1);

/*
| 公開の route の一覧（tests/Guard/RouteCoverageTest.php が合わせて見る）。機能の PR ごとにファイルを 1 つ足す。
| 1 行は [method（| でつなぐ）, uri, name]。
*/

return [
    ['GET|HEAD', 'ops/login', 'public.ops.login'],
    ['POST', 'ops/login', 'public.ops.login.store'],
    ['GET|HEAD', 'ops/login/code', 'public.ops.login.code'],
    ['POST', 'ops/login/code', 'public.ops.login.code.store'],
    ['POST', 'ops/login/code/resend', 'public.ops.login.code.resend'],
    ['POST', 'ops/login/code/cancel', 'public.ops.login.code.cancel'],
    ['GET|HEAD', 'ops/forgot', 'public.ops.forgot'],
    ['POST', 'ops/forgot', 'public.ops.forgot.store'],
    ['GET|HEAD', 'ops/reset', 'public.ops.reset'],
    ['POST', 'ops/reset/check', 'public.ops.reset.check'],
    ['POST', 'ops/reset', 'public.ops.reset.store'],
    ['GET|HEAD', 'ops/welcome', 'public.ops.welcome'],
    ['POST', 'ops/welcome/check', 'public.ops.welcome.check'],
    ['POST', 'ops/welcome', 'public.ops.welcome.store'],
];
