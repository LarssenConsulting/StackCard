<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** The company that runs StackCard, on the header of every report: name, details, logo (table `settings`). */
class CompanySettings
{
    public static function name(): ?string
    {
        return self::stored()['company_name'] ?? null;
    }

    public static function details(): ?string
    {
        return self::stored()['company_details'] ?? null;
    }

    /** Path on the private disk, or null. */
    public static function logoPath(): ?string
    {
        return self::stored()['company_logo'] ?? null;
    }

    public static function save(?string $name, ?string $details, ?string $logoPath): void
    {
        $old = self::logoPath();
        foreach (['company_name' => $name, 'company_details' => $details, 'company_logo' => $logoPath] as $key => $value) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => filled($value) ? $value : null]);
        }
        if ($old && $old !== $logoPath) {
            Storage::disk('local')->delete($old);
        }
    }

    /** @return array<string, string|null> */
    private static function stored(): array
    {
        return DB::table('settings')->whereIn('key', ['company_name', 'company_details', 'company_logo'])->pluck('value', 'key')->all();
    }
}
