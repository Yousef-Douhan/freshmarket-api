<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * أساس كل نماذج المشروع.
 * الأعمدة الزمنية DATETIME(3)، لذلك نحفظ الأجزاء من الثانية (ملّي ثانية)
 * حتى لا يضيع ترتيب العمليات المتقاربة في المزامنة والسجلات.
 */
abstract class BaseModel extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.v';
}
