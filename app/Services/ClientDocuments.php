<?php

namespace App\Services;

use App\Models\Client;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Where a client's policy document lives. It carries MyKad and policy details,
 * so it is kept on the private disk and served only through
 * clients.document (staff) or a signed lookup.document link (the customer).
 * Older releases wrote to the public disk; makePrivate() moves those across.
 */
class ClientDocuments
{
    public const DISK = 'local';

    public function store(UploadedFile $file): string
    {
        return $file->store('documents', self::DISK);
    }

    /** Delete a stored document wherever it is (private, or legacy public). */
    public function delete(?string $path): void
    {
        if (! $path) {
            return;
        }

        Storage::disk(self::DISK)->delete($path);
        Storage::disk('public')->delete($path);
    }

    /** Move a legacy public copy to the private disk. Safe to repeat. */
    public function makePrivate(Client $client): bool
    {
        $path = $client->document_path;

        if (! $path || ! Storage::disk('public')->exists($path)) {
            return false;
        }

        if (! Storage::disk(self::DISK)->exists($path)) {
            Storage::disk(self::DISK)->put($path, Storage::disk('public')->get($path));
        }

        Storage::disk('public')->delete($path);

        return true;
    }

    /** An inline response for the document, or a 404. */
    public function respond(Client $client)
    {
        $this->makePrivate($client);

        $path = $client->document_path;

        abort_unless($path && Storage::disk(self::DISK)->exists($path), 404);

        return Storage::disk(self::DISK)->response($path, $client->document_name ?: basename($path), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }
}
