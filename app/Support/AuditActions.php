<?php

namespace App\Support;

/**
 * العمليات التي تُسجَّل في سجل النشاط: اسم المسار (بدون api.v1.) => [الوصف العربي، المجموعة].
 * أي مسار كتابة غير موجود هنا لا يُسجَّل (مثل حفظ مسودة الجرد أو قراءة الإشعارات).
 */
final class AuditActions
{
    public const ACTIONS = [
        'auth.login' => ['تسجيل دخول', 'users'],
        'auth.logout' => ['تسجيل خروج', 'users'],
        'me.pin' => ['تغيير رمز PIN', 'users'],

        'products.store' => ['إضافة منتج', 'catalog'],
        'products.update' => ['تعديل منتج', 'catalog'],
        'products.image.store' => ['رفع صورة منتج', 'catalog'],
        'products.image.destroy' => ['حذف صورة منتج', 'catalog'],
        'prices.apply' => ['تغيير الأسعار', 'catalog'],

        'customers.store' => ['إضافة عميل', 'sales'],
        'customers.update' => ['تعديل عميل', 'sales'],
        'sales.store' => ['فاتورة بيع', 'sales'],
        'sales.void' => ['إلغاء فاتورة بيع', 'sales'],
        'sales.returns.store' => ['مرتجع مبيعات', 'sales'],
        'payments.store' => ['دفعة من عميل', 'money'],

        'suppliers.store' => ['إضافة مورد', 'stock'],
        'suppliers.update' => ['تعديل مورد', 'stock'],
        'supplier-payments.store' => ['دفعة لمورد', 'money'],
        'purchases.store' => ['فاتورة شراء', 'stock'],
        'purchases.void' => ['إلغاء فاتورة شراء', 'stock'],

        'stock.wastage' => ['تسجيل تالف', 'stock'],
        'stock.adjust' => ['تسوية مخزون', 'stock'],
        'stock-counts.store' => ['بدء جرد', 'stock'],
        'stock-counts.approve' => ['اعتماد جرد', 'stock'],
        'stock-counts.cancel' => ['إلغاء جرد', 'stock'],

        'cash-shifts.store' => ['فتح وردية', 'money'],
        'cash-shifts.close' => ['إغلاق وردية', 'money'],
        'cash-accounts.transfer' => ['تحويل بين الحسابات', 'money'],
        'cash-movements.store' => ['حركة صندوق', 'money'],
        'expense-categories.store' => ['إضافة نوع مصروف', 'money'],
        'expenses.store' => ['مصروف', 'money'],
        'expenses.void' => ['إلغاء مصروف', 'money'],

        'users.store' => ['إضافة مستخدم', 'users'],
        'users.update' => ['تعديل مستخدم', 'users'],
        'users.password' => ['تغيير كلمة مرور مستخدم', 'users'],
        'devices.revoke' => ['إيقاف جهاز', 'users'],
        'devices.restore' => ['إعادة تفعيل جهاز', 'users'],

        'sync.push' => ['مزامنة عمليات من الجهاز', 'system'],
    ];

    public const CATEGORIES = [
        'sales' => 'المبيعات والعملاء',
        'money' => 'الصندوق والدفعات',
        'stock' => 'المخزون والمشتريات',
        'catalog' => 'المنتجات والأسعار',
        'users' => 'المستخدمون والدخول',
        'system' => 'المزامنة',
    ];

    public static function label(string $action): string
    {
        return self::ACTIONS[$action][0] ?? $action;
    }

    public static function category(string $action): ?string
    {
        return self::ACTIONS[$action][1] ?? null;
    }
}
