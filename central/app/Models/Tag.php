<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/**
 * A label an admin puts on servers. Its slug names the Ansible group `tag_<slug>` and is fixed once the
 * tag exists, so renaming the label never breaks a playbook. The pattern keeps Jinja out of the inventory.
 */
class Tag extends Model
{
    public const SLUG_PATTERN = '^[a-z0-9]+(_[a-z0-9]+)*$';

    public const SLUG_MAX = 48;

    public const NAME_MAX = 64;

    public const GROUP_PREFIX = 'tag_';

    /** Filament colours offered for the badge; null shows as gray. */
    public const COLORS = [
        'gray' => 'Gris',
        'primary' => 'Couleur principale',
        'success' => 'Vert',
        'warning' => 'Orange',
        'danger' => 'Rouge',
        'info' => 'Bleu',
    ];

    protected $fillable = ['name', 'slug', 'color'];

    protected static function booted(): void
    {
        // The inventory emits the slug as a group name: enforced here, not only by the form.
        static::saving(function (Tag $tag) {
            if (! self::isValidSlug((string) $tag->slug)) {
                throw new \InvalidArgumentException("Identifiant de tag invalide : {$tag->slug}");
            }
        });

        static::updating(function (Tag $tag) {
            if ($tag->isDirty('slug')) {
                throw new \LogicException('Le slug d’un tag ne peut plus changer : c’est le nom de son groupe Ansible.');
            }
        });
    }

    public static function isValidSlug(string $slug): bool
    {
        return strlen($slug) <= self::SLUG_MAX && preg_match('/'.self::SLUG_PATTERN.'/', $slug) === 1;
    }

    public static function slugFrom(string $name): string
    {
        $slug = (string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(Str::ascii($name)));

        return trim(substr(trim($slug, '_'), 0, self::SLUG_MAX), '_');
    }

    public function groupName(): string
    {
        return self::GROUP_PREFIX.$this->slug;
    }

    public function servers(): BelongsToMany
    {
        return $this->belongsToMany(Server::class);
    }
}
