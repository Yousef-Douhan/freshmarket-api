<?php

use Illuminate\Support\Facades\Route;

// واجهة الموقع (React): كل العناوين غير الـ API تعرض نفس الصفحة، والتنقل داخلها يتم في المتصفح.
Route::view('/{path?}', 'app')
    ->where('path', '(?!api/|api$|up$|storage/|build/).*')
    ->name('app');
