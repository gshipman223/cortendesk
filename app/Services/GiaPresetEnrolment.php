<?php

// Added by GIA Consulting (gia-enrol). Maps RustDesk 1.5.x preset options (sent in
// /api/sysinfo by clients whose custom config sets them) onto CortenDesk data:
//   preset-user-name          -> devices.user_id        (only if unset; user must exist)
//   preset-device-group-name  -> devices.device_group_id (only if unset; group must exist)
//   preset-address-book-name  -> address_book_entries row (book must exist; owned by the preset user when given)
//   preset-address-book-tag   -> tag on that entry (tag created in that book if missing)
//   preset-address-book-alias / -note -> entry alias / note on first add
// Never creates users, groups or address books, never touches passwords, and skips
// devices that are pending approval. No credentials are involved.

namespace App\Services;

use App\Models\AddressBook;
use App\Models\AddressBookEntry;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Tag;
use App\Models\User;

class GiaPresetEnrolment
{
    public static bool $applying = false;

    public static function apply(Device $device, array $input): void
    {
        $get = fn (string $k): string => mb_substr(trim((string) ($input[$k] ?? '')), 0, 190);
        $userName = $get('preset-user-name');
        $groupName = $get('preset-device-group-name');
        $bookName = $get('preset-address-book-name');
        $tagName = $get('preset-address-book-tag');
        $alias = $get('preset-address-book-alias');
        $note = $get('preset-address-book-note');

        if ($userName === '' && $groupName === '' && $bookName === '') {
            return;
        }
        if ($device->isPending()) {
            return;
        }

        $user = $userName !== '' ? User::where('username', $userName)->first() : null;
        $changes = [];
        if ($user !== null && empty($device->user_id)) {
            $changes['user_id'] = $user->id;
        }
        if ($groupName !== '' && empty($device->device_group_id)) {
            $group = DeviceGroup::where('name', $groupName)->first();
            if ($group !== null) {
                $changes['device_group_id'] = $group->id;
            }
        }

        self::$applying = true;
        try {
            if ($changes) {
                $device->forceFill($changes)->save();
            }
            if ($bookName !== '') {
                self::addToBook($device, $bookName, $user, $tagName, $alias, $note);
            }
        } finally {
            self::$applying = false;
        }
    }

    private static function addToBook(Device $device, string $bookName, ?User $user, string $tagName, string $alias, string $note): void
    {
        $q = AddressBook::where('name', $bookName);
        if ($user !== null) {
            $q->where('owner_user_id', $user->id);
        }
        $book = $q->orderBy('id')->first();
        if ($book === null) {
            return;
        }

        $entry = AddressBookEntry::firstOrNew(['address_book_id' => $book->id, 'rustdesk_id' => $device->rustdesk_id]);
        $dirty = false;
        if (! $entry->exists) {
            $entry->alias = $alias !== '' ? $alias : (string) ($device->alias ?: $device->hostname);
            $entry->hostname = (string) $device->hostname;
            $entry->username = (string) $device->username;
            $entry->platform = self::platform((string) $device->os);
            $entry->note = $note !== '' ? $note : null;
            $entry->tag_ids = [];
            $dirty = true;
        }
        if ($tagName !== '') {
            $tag = Tag::firstOrCreate(['address_book_id' => $book->id, 'name' => $tagName], ['color' => 0]);
            $ids = array_map('intval', (array) ($entry->tag_ids ?? []));
            if (! in_array((int) $tag->id, $ids, true)) {
                $ids[] = (int) $tag->id;
                $entry->tag_ids = $ids;
                $dirty = true;
            }
        }
        if ($dirty) {
            $entry->save();
            $book->touch();
        }
    }

    private static function platform(string $os): string
    {
        $os = strtolower($os);

        return match (true) {
            str_starts_with($os, 'windows') => 'Windows',
            str_starts_with($os, 'macos') || str_contains($os, 'mac os') => 'Mac OS',
            str_starts_with($os, 'linux') => 'Linux',
            str_starts_with($os, 'android') => 'Android',
            default => '',
        };
    }
}
