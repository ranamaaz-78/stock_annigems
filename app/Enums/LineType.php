<?php

namespace App\Enums;

/**
 * LineType
 *
 * Distinguishes jewellery piece lines, loose stone lines and custom lines (a
 * typed name and price, such as a making charge) on documents.
 */
enum LineType: string
{
    case JEWELLERY_ITEM = 'jewellery_item';
    case LOOSE_STONE = 'loose_stone';
    case CUSTOM = 'custom';

    /**
     * A custom line is only a charge: it never touches stock.
     */
    public function movesStock(): bool
    {
        return $this !== self::CUSTOM;
    }

    /**
     * Human-readable label.
     */
    public function label(): string
    {
        return __(match ($this) {
            self::JEWELLERY_ITEM => 'Jewellery item',
            self::LOOSE_STONE => 'Loose stone',
            self::CUSTOM => 'Custom item',
        });
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
