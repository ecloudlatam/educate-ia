<?php

namespace App\Filament\Resources\RoleResource\Pages;

use App\Access\Application\ManageRoleGrants;
use App\Filament\Resources\RoleResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['permissions'] = app(ManageRoleGrants::class)->names($this->record);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $allowed = array_keys(RoleResource::PERMISSIONS[$record->name] ?? []);
        app(ManageRoleGrants::class)->update($record, $allowed, $data['permissions'] ?? []);

        return $record;
    }
}
