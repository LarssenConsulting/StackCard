<?php

namespace App\Filament\Concerns;

use App\Models\User;

/**
 * Keeps the « rows per page » choice of a list on the account (users.table_preferences, one entry per resource),
 * instead of the session only, so it survives a logout or another browser.
 */
trait RemembersRecordsPerPage
{
    public function updatedTableRecordsPerPage(): void
    {
        parent::updatedTableRecordsPerPage();

        $user = auth()->user();
        if ($user instanceof User) {
            $preferences = $user->table_preferences ?? [];
            $preferences[static::getResource()::getSlug()]['per_page'] = self::normalizePerPage($this->getTableRecordsPerPage());
            $user->forceFill(['table_preferences' => $preferences])->save();
        }
    }

    public function getDefaultTableRecordsPerPageSelectOption(): int | string
    {
        $user = auth()->user();
        $saved = $user instanceof User ? ($user->table_preferences[static::getResource()::getSlug()]['per_page'] ?? null) : null;
        $saved = self::normalizePerPage($saved);

        // A choice the list no longer offers falls back to Filament's own default.
        return $saved !== null && in_array($saved, $this->getTable()->getPaginationPageOptions(), true)
            ? $saved
            : parent::getDefaultTableRecordsPerPageSelectOption();
    }

    /** The browser's select sends "50", while the list offers the integer 50 (and the string "all"). */
    private static function normalizePerPage(mixed $value): mixed
    {
        return is_string($value) && ctype_digit($value) ? (int) $value : $value;
    }
}
