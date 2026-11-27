<?php

namespace App\Filament\Resources\EqubLeaveRequests\Pages;

use App\Filament\Resources\EqubLeaveRequests\EqubLeaveRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListEqubLeaveRequests extends ListRecords
{
    protected static string $resource = EqubLeaveRequestResource::class;

    public function getSubheading(): ?string
    {
        return __('filament.leave_request.subheading');
    }
}
