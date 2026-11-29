<?php

declare(strict_types=1);

namespace App\Support\Crypto;

use RuntimeException;

/**
 * PII の暗号文を戻せないときに投げる（鍵の取り違え・壊れた暗号文・形の崩れ）。
 * メッセージに暗号文も平文も載せない。
 */
final class PiiDecryptFailed extends RuntimeException {}
