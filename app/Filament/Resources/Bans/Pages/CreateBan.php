<?php

namespace App\Filament\Resources\Bans\Pages;

use App\Filament\Resources\Bans\BanResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateBan extends CreateRecord
{
    protected static string $resource = BanResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return __('Ban someone');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['banned_by'] = Auth::id();

        // Permanent: the date field is hidden, so make sure nothing lingers.
        if (! array_key_exists('banned_until', $data)) {
            $data['banned_until'] = null;
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('Banned. They are signed out on their next request.');
    }
}
