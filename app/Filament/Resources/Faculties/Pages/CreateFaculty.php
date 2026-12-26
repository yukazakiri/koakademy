<?php

declare(strict_types=1);

namespace App\Filament\Resources\Faculties\Pages;

use App\Filament\Resources\Faculties\FacultyResource;
use App\Services\IdentifierGenerator;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Override;

final class CreateFaculty extends CreateRecord
{
    #[Override]
    protected static string $resource = FacultyResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    #[Override]
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $generator = app(IdentifierGenerator::class);
            $submitted = mb_trim((string) ($data['faculty_id_number'] ?? ''));

            if ($submitted === '' || $submitted === $generator->preview(IdentifierGenerator::Staff)) {
                $data['faculty_id_number'] = $generator->generate(IdentifierGenerator::Staff);
            }

            return parent::handleRecordCreation($data);
        });
    }
}
