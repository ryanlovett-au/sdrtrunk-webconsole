<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Operator = 'operator';

    /**
     * Human readable label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Admin => __('Admin'),
            self::Operator => __('Operator'),
        };
    }
}
