<?php

namespace App\Services\Sync;

use RuntimeException;

/** إلغاء لمستند أُلغي مسبقاً (غالباً من جهاز آخر) ← يُرفض بـ already_voided دون أثر. */
final class AlreadyVoided extends RuntimeException {}
