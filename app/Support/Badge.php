<?php

declare(strict_types=1);

namespace App\Support;

use BackedEnum;

/** Bentuk badge status seragam untuk web dan app: {value, label, color, icon} dari satu Enum. */
final class Badge
{
    /** @return array{value: string, label: string, color: string, icon: string} */
    public static function of(BackedEnum $enum): array
    {
        return [
            'value' => (string) $enum->value,
            'label' => $enum->label(),
            'color' => $enum->color(),
            'icon' => $enum->icon(),
        ];
    }
}
