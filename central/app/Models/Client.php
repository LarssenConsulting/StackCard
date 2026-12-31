<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** A customer whose servers StackCard follows: its logo goes on their reports. Managed by admins (ClientPolicy). */
class Client extends Model
{
    protected $fillable = ['name', 'logo_path', 'rssi_name', 'rssi_email', 'notes'];

    protected static function booted(): void
    {
        // The servers stay (client_id is nulled by the foreign key); the logo goes with the client.
        static::deleted(function (Client $client) {
            if ($client->logo_path) {
                Storage::disk('local')->delete($client->logo_path);
            }
        });
        static::updating(function (Client $client) {
            $old = $client->getOriginal('logo_path');
            if ($client->isDirty('logo_path') && $old) {
                Storage::disk('local')->delete($old);
            }
        });
    }

    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }
}
