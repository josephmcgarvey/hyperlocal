<?php

namespace App\Filament\Resources\EnrollmentTokens\Pages;

use App\Enums\AuditAction;
use App\Filament\Resources\EnrollmentTokens\EnrollmentTokenResource;
use App\Models\EnrollmentToken;
use App\Services\Audit\AuditRecorder;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateEnrollmentToken extends CreateRecord
{
    protected static string $resource = EnrollmentTokenResource::class;

    /**
     * The generated secret, held only for the length of this request so it can
     * be shown once. It is never assigned to the model and never persisted.
     */
    private ?string $plaintext = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->plaintext = EnrollmentToken::generatePlaintext();

        $data['token_hash'] = EnrollmentToken::hashPlaintext($this->plaintext);
        $data['prefix'] = EnrollmentToken::prefixOf($this->plaintext);
        $data['created_by_id'] = auth()->id();

        return $data;
    }

    protected function afterCreate(): void
    {
        app(AuditRecorder::class)->record(
            AuditAction::EnrollmentTokenCreated,
            $this->record,
            ['after' => [
                'prefix' => $this->record->prefix,
                'reusable' => $this->record->reusable,
                'max_uses' => $this->record->max_uses,
                'expires_at' => $this->record->expires_at?->toIso8601String(),
            ]],
        );

        // The only time this value is ever displayed. The notification is
        // persistent so it cannot be missed by navigating away.
        Notification::make()
            ->title('Enrollment token created')
            ->body($this->plaintext)
            ->persistent()
            ->success()
            ->send();

        $this->plaintext = null;
    }

    protected function getCreatedNotification(): ?Notification
    {
        // Suppressed: the token notification above already reports the outcome.
        return null;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
