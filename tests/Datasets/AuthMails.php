<?php

declare(strict_types=1);

use App\Mail\Kitchen\AlreadyRegisteredMail;
use App\Mail\Kitchen\InvitationMail;
use App\Mail\Kitchen\PasswordResetMail as KitchenPasswordResetMail;
use App\Mail\Kitchen\RegisteredMail;
use App\Mail\Kitchen\SignupLinkMail;
use App\Mail\LoginCodeMail;
use App\Mail\Ops\InviteMail;
use App\Mail\Ops\KitchenStartedNoticeMail;
use App\Mail\Ops\PasswordResetMail as OpsPasswordResetMail;
use App\Mail\QueuedMailable;

// 店のオーナーと運営者への 10 のメール。KitchenMailsTest と OpsMailsTest で使う。

const KITCHEN_MAIL_TO = 'owner@hirutasu.example.jp';
const KITCHEN_SIGNUP_URL = 'https://hirutasu.example.jp/kitchen/welcome?token=signup-token-abc';
const KITCHEN_LOGIN_URL = 'https://hirutasu.example.jp/kitchen/login';
const KITCHEN_FORGOT_URL = 'https://hirutasu.example.jp/kitchen/forgot';
const KITCHEN_RESET_URL = 'https://hirutasu.example.jp/kitchen/reset?token=reset-token-xyz&email=owner%40hirutasu.example.jp';

const OPS_MAIL_TO = 'operator@hirutasu.example.jp';
const OPS_INVITE_URL = 'https://hirutasu.example.jp/ops/welcome?token=invite-token-abc&email=operator%40hirutasu.example.jp';
const OPS_FORGOT_URL = 'https://hirutasu.example.jp/ops/forgot';
const OPS_RESET_URL = 'https://hirutasu.example.jp/ops/reset?token=reset-token-xyz&email=operator%40hirutasu.example.jp';

// 1 行の中身: メールを作る閉包・宛先・キューの表に平文で出てはいけない字・本文に 1 行で入るリンク。
dataset('auth mails', [
    '店: 登録のリンク' => [
        fn (): QueuedMailable => new SignupLinkMail(KITCHEN_SIGNUP_URL),
        KITCHEN_MAIL_TO,
        [KITCHEN_SIGNUP_URL, 'signup-token-abc'],
        [KITCHEN_SIGNUP_URL],
    ],
    '店: 招待' => [
        fn (): QueuedMailable => new InvitationMail(KITCHEN_SIGNUP_URL),
        KITCHEN_MAIL_TO,
        [KITCHEN_SIGNUP_URL, 'signup-token-abc'],
        [KITCHEN_SIGNUP_URL],
    ],
    '店: もう登録がある' => [
        fn (): QueuedMailable => new AlreadyRegisteredMail(KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL),
        KITCHEN_MAIL_TO,
        [KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL],
        [KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL],
    ],
    '店: 登録が済んだ' => [
        fn (): QueuedMailable => new RegisteredMail(KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL),
        KITCHEN_MAIL_TO,
        [KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL],
        [KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL],
    ],
    '店: 再設定' => [
        fn (): QueuedMailable => new KitchenPasswordResetMail(KITCHEN_RESET_URL),
        KITCHEN_MAIL_TO,
        [KITCHEN_RESET_URL, 'reset-token-xyz'],
        [KITCHEN_RESET_URL],
    ],
    '店: ログインの確認コード' => [
        fn (): QueuedMailable => new LoginCodeMail('012345', KITCHEN_FORGOT_URL),
        KITCHEN_MAIL_TO,
        ['012345'],
        ['012345', KITCHEN_FORGOT_URL],
    ],
    '運営者: 招待' => [
        fn (): QueuedMailable => new InviteMail(OPS_INVITE_URL),
        OPS_MAIL_TO,
        [OPS_INVITE_URL, 'invite-token-abc'],
        [OPS_INVITE_URL],
    ],
    '運営者: 再設定' => [
        fn (): QueuedMailable => new OpsPasswordResetMail(OPS_RESET_URL),
        OPS_MAIL_TO,
        [OPS_RESET_URL, 'reset-token-xyz'],
        [OPS_RESET_URL],
    ],
    '運営者: ログインの確認コード' => [
        fn (): QueuedMailable => new LoginCodeMail('987654', OPS_FORGOT_URL),
        OPS_MAIL_TO,
        ['987654'],
        ['987654', OPS_FORGOT_URL],
    ],
    '運営者: 店の登録の知らせ' => [
        fn (): QueuedMailable => new KitchenStartedNoticeMail('ひるたす弁当', '2026-11-29 12:34', 42),
        OPS_MAIL_TO,
        ['ひるたす弁当'],
        [],
    ],
]);
