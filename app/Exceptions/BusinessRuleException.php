<?php

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * مخالفة لقاعدة عمل (سعر سالب، سطر مكرر، طريقة تسعير غير صالحة...).
 * تُعاد للتطبيق 422 برسالتها العربية. أي InvalidArgumentException أخرى
 * تبقى خطأ برمجياً (500) ولا تُخفى.
 */
class BusinessRuleException extends InvalidArgumentException {}
