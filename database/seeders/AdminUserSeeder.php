<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * حساب المدير الأول. كلمة المرور من ADMIN_INITIAL_PASSWORD في .env،
 * ويجب تغييرها بعد أول دخول.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $password = env('ADMIN_INITIAL_PASSWORD');

        if (blank($password)) {
            $this->command?->error('ADMIN_INITIAL_PASSWORD غير موجود في ملف .env - لم يُنشأ حساب المدير.');

            return;
        }

        $admin = User::firstOrCreate(
            ['username' => 'admin'],
            [
                'branch_id' => 1,
                'name' => 'المدير',
                'password' => $password,
                'locale' => 'ar',
                'is_active' => true,
            ]
        );

        $admin->syncRoles([RolesAndPermissionsSeeder::ADMIN]);

        $this->command?->info('حساب المدير: admin - غيّر كلمة المرور بعد أول دخول.');
    }
}
