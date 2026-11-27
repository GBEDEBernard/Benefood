<?php

namespace App\Services;

use App\Enums\ClientDocumentStatus;
use App\Enums\DriverDocumentStatus;
use App\Enums\VendorDocumentStatus;
use App\Models\ClientProfile;
use App\Models\DriverProfile;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Point d'entrée unique pour l'envoi et le remplacement des pièces d'identité
 * des trois rôles.
 *
 * Les fichiers restent sur le disque privé et ne sont jamais exposés par une
 * URL publique. Une pièce remplacée est historisée (`superseded`) et la nouvelle
 * repasse toujours en `submitted`, même si l'ancienne était validée.
 *
 * La photo du titulaire alimente aussi l'avatar public, UNE SEULE fois : dès
 * que l'utilisateur a choisi son propre avatar (`avatar_is_custom`), un renvoi
 * de la pièce ne peut plus l'écraser.
 */
final class IdentityDocumentService
{
    /** Types de pièces qui représentent le visage du titulaire. */
    private const HOLDER_TYPES = [
        'client' => 'selfie',
        'driver' => 'photo',
        'vendor' => 'holder_photo',
    ];

    /**
     * @return array<int, string>
     */
    public static function fileRules(string $role, ?string $type): array
    {
        if ($type !== null && self::HOLDER_TYPES[$role] === $type) {
            return ['required', 'file', 'image', 'mimes:jpeg,png,webp', 'max:5120'];
        }

        return ['required', 'file', 'mimes:pdf,jpeg,png,webp', 'max:5120'];
    }

    /**
     * @param  class-string<ClientDocumentStatus|DriverDocumentStatus|VendorDocumentStatus>  $statusEnum
     */
    public function store(
        Model $profile,
        UploadedFile $file,
        string $type,
        string $statusEnumClass,
        ?User $actor = null,
    ): Model {
        $role = $this->roleFor($profile);
        $directory = [
            'client' => "client-documents/{$profile->getKey()}",
            'driver' => "driver-documents/{$profile->getKey()}",
            'vendor' => "vendor-documents/{$profile->getKey()}",
        ][$role];
        $filename = $type.'-'.uniqid('', true).'.'.$this->extension($file);
        $path = $file->storeAs($directory, $filename, 'private');

        $previous = $profile->documents()
            ->where('type', $type)
            ->where('status', '!=', $statusEnumClass::Superseded->value)
            ->latest()
            ->first();

        if ($previous !== null) {
            $previous->update(['status' => $statusEnumClass::Superseded->value]);
        }

        $attributes = [
            'type' => $type,
            'file_path' => $path,
            'status' => $statusEnumClass::Submitted->value,
        ];

        if ($profile instanceof Vendor && $actor !== null) {
            $attributes['submitted_by'] = $actor->id;
        }

        /** @var Model $document */
        $document = $profile->documents()->create($attributes);

        if ($previous !== null) {
            $previous->update(['replaces_document_id' => $document->getKey()]);
        }

        if ($actor !== null && self::HOLDER_TYPES[$role] === $type) {
            $this->syncAvatarFromHolderPhoto($actor, $file);
        }

        return $document;
    }

    /**
     * Règle d'ownership de l'avatar : une photo du titulaire ne remplace que
     * l'avatar généré automatiquement. Un avatar choisi explicitement reste
     * intact, même après un nouvel envoi de la pièce.
     */
    private function syncAvatarFromHolderPhoto(User $user, UploadedFile $file): void
    {
        if ($user->avatar_is_custom) {
            return;
        }

        $path = $file->storeAs(
            'avatars',
            $user->id.'-'.Str::random(8).'.'.$this->extension($file),
            'public',
        );

        if ($user->avatar_path !== null && $user->avatar_path !== '') {
            Storage::disk('public')->delete($user->avatar_path);
        }

        $user->update(['avatar_path' => $path]);
    }

    private function roleFor(Model $profile): string
    {
        return match (true) {
            $profile instanceof ClientProfile => 'client',
            $profile instanceof DriverProfile => 'driver',
            $profile instanceof Vendor => 'vendor',
            default => throw new \InvalidArgumentException('Profil de pièce non pris en charge.'),
        };
    }

    private function extension(UploadedFile $file): string
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        return $extension === '' ? 'bin' : $extension;
    }
}
