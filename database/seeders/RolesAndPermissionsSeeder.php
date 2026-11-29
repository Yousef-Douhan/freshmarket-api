<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * مصفوفة الصلاحيات الافتراضية (القسم 2 في وثيقة التحليل).
 * المدير يستطيع تعديلها لاحقاً من الواجهة دون تغيير الكود.
 * لا توجد صلاحية حذف لأي مستند مالي: المتاح فقط الإلغاء بقيد عكسي.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public const ADMIN = 'admin';
    public const CASHIER = 'cashier';
    public const INVENTORY_MANAGER = 'inventory_manager';

    /** @var array<string, string> الاسم => الوصف */
    public const PERMISSIONS = [
        'sales.create' => 'إنشاء فاتورة بيع',
        'invoices.print' => 'طباعة ومشاركة الفواتير',
        'sales.discount' => 'خصم على البند أو الفاتورة ضمن الحد المسموح',
        'sales.price_override' => 'سعر خاص لعملية بيع',
        'sales.on_credit' => 'البيع بالدين',
        'sales.void' => 'إلغاء فاتورة',
        'sales.return' => 'مرتجع مبيعات',
        'payments.receive' => 'استلام دفعة من عميل',
        'payments.reverse' => 'عكس دفعة',
        'customers.create' => 'إضافة عميل',
        'customers.manage' => 'إدارة العملاء وسقوف الدين',
        'products.manage' => 'إدارة المنتجات والوحدات',
        'prices.update' => 'تغيير الأسعار',
        'suppliers.manage' => 'إدارة الموردين',
        'suppliers.pay' => 'الدفع للموردين',
        'purchases.manage' => 'فواتير الشراء',
        'purchases.void' => 'إلغاء فاتورة شراء',
        'stock.wastage' => 'تسجيل التالف',
        'stock.count' => 'الجرد',
        'stock.adjust' => 'تسوية المخزون',
        'stock.approve_count' => 'اعتماد الجرد',
        'expenses.create' => 'تسجيل مصروف',
        'cash.shift' => 'فتح وإغلاق وردية الصندوق',
        'cash.manage' => 'تحويلات الصندوق وسحب المالك وإلغاء المصروفات',
        'reports.financial' => 'التقارير المالية والأرباح',
        'reports.stock' => 'تقارير المخزون',
        'users.manage' => 'إدارة المستخدمين والأدوار',
        'settings.manage' => 'إعدادات المحل',
        'audit.view' => 'عرض سجل النشاط',
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (array_keys(self::PERMISSIONS) as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::findOrCreate(self::ADMIN, 'web')
            ->syncPermissions(array_keys(self::PERMISSIONS));

        Role::findOrCreate(self::CASHIER, 'web')->syncPermissions([
            'sales.create',
            'invoices.print',
            'sales.discount',
            'sales.on_credit',
            'payments.receive',
            'customers.create',
            'expenses.create',
            'cash.shift',
        ]);

        Role::findOrCreate(self::INVENTORY_MANAGER, 'web')->syncPermissions([
            'products.manage',
            'prices.update',
            'suppliers.manage',
            'purchases.manage',
            'stock.wastage',
            'stock.count',
            'stock.adjust',
            'reports.stock',
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
