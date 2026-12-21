<?php

namespace App\Enums;

enum InstanceStatus: string
{
    case Online = 'online';
    case Offline = 'offline';

    /** sdrtrunk refused the API token */
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Online => __('Online'),
            self::Offline => __('Offline'),
            self::Rejected => __('Token refused'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Online => 'green',
            self::Offline => 'zinc',
            self::Rejected => 'red',
        };
    }
}
