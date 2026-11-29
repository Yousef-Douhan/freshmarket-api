<?php

namespace App\Enums;

enum CashMovementType: string
{
    case Opening = 'opening';
    case SalePayment = 'sale_payment';
    case CustomerPayment = 'customer_payment';
    case Refund = 'refund';
    case SupplierPayment = 'supplier_payment';
    case Expense = 'expense';
    case Deposit = 'deposit';
    case Withdrawal = 'withdrawal';
    case OwnerDraw = 'owner_draw';
    case ShiftDifference = 'shift_difference';
    case Reversal = 'reversal';
}
