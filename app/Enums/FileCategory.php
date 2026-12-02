<?php

namespace App\Enums;

enum FileCategory: string
{
    case ShopLogo = 'shop_logo';
    case ProductImage = 'product_image';
    case CategoryImage = 'category_image';
    case CustomerDocument = 'customer_document';
    case PaymentProof = 'payment_proof';
    case ExpenseDocument = 'expense_document';
    case Invoice = 'invoice';
    case Receipt = 'receipt';
    case Report = 'report';

    public function isImage(): bool
    {
        return in_array($this, [self::ShopLogo, self::ProductImage, self::CategoryImage], true);
    }

    public function isUploadable(): bool
    {
        return ! in_array($this, [self::Invoice, self::Receipt, self::Report], true);
    }

    public function requiredPermission(): string
    {
        return match ($this) {
            self::ShopLogo => 'shop.settings.update',
            self::ProductImage => 'shop.products.update',
            self::CategoryImage => 'shop.categories.manage',
            self::CustomerDocument => 'customers.manage',
            self::PaymentProof => 'payments.view',
            self::ExpenseDocument => 'expenses.manage',
            self::Invoice, self::Receipt, self::Report => 'reports.view',
        };
    }
}
