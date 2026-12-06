<?php

namespace App\Enums;

enum AzurePermissionPreset: string
{
    case ReadOnly = 'read_only';
    case WriteOnly = 'write_only';
    case ReadWrite = 'read_write';
    case FullAccess = 'full_access';
    case Custom = 'custom';

    /**
     * Canonical Azure container SAS permission order.
     *
     * @var list<string>
     */
    public const CANONICAL_ORDER = ['r', 'a', 'c', 'w', 'd', 'l'];

    /**
     * Get the canonical Azure SAS permission flags for this preset.
     */
    public function defaultPermissions(): string
    {
        return match ($this) {
            self::ReadOnly => 'rl',
            self::WriteOnly => 'acw',
            self::ReadWrite => 'racwl',
            self::FullAccess => 'racwdl',
            self::Custom => 'rl',
        };
    }

    /**
     * Get a human-readable label for the preset.
     */
    public function label(): string
    {
        return match ($this) {
            self::ReadOnly => 'Read Only (Read & List)',
            self::WriteOnly => 'Write Only (Add, Create, Write)',
            self::ReadWrite => 'Read & Write (No Delete)',
            self::FullAccess => 'Full Container Access',
            self::Custom => 'Custom Permissions',
        };
    }

    /**
     * Normalize an arbitrary permission string into canonical Azure SAS order (racwdl).
     */
    public static function normalizePermissions(string $permissions): string
    {
        $chars = str_split(strtolower($permissions));
        $selected = [];

        foreach (self::CANONICAL_ORDER as $flag) {
            if (in_array($flag, $chars, true)) {
                $selected[] = $flag;
            }
        }

        return implode('', $selected);
    }

    /**
     * Expand canonical permission flags into human-readable labels.
     *
     * @return list<string>
     */
    public static function describePermissions(string $permissions): array
    {
        $map = [
            'r' => 'Read',
            'a' => 'Add',
            'c' => 'Create',
            'w' => 'Write',
            'd' => 'Delete',
            'l' => 'List',
        ];

        $labels = [];
        foreach (str_split(self::normalizePermissions($permissions)) as $flag) {
            if (isset($map[$flag])) {
                $labels[] = $map[$flag];
            }
        }

        return $labels;
    }
}
