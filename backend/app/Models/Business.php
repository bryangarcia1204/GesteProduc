<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Business extends Model
{
    protected $fillable = ['name', 'slug', 'type', 'db_driver', 'db_name', 'modules', 'currency', 'status', 'owner_id', 'port', 'custom_domain', 'custom_domain_token', 'custom_domain_verified_at'];

    protected $hidden = ['db_name', 'custom_domain_token'];

    protected $appends = ['type_info'];

    protected function casts(): array
    {
        return ['modules' => 'array', 'custom_domain_verified_at' => 'datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    /** Staff accounts that belong only to this business. */
    public function staff(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** First free port for a new business. */
    public static function nextPort(): int
    {
        return max((int) static::max('port') + 1, (int) config('portal.port_start'));
    }

    /** Addresses where the public page is shown and the staff signs in. */
    public function getPortalAttribute(): array
    {
        $c = config('portal');
        $scheme = $c['scheme'].'://';
        $frontPort = $c['frontend_port'] ? ':'.$c['frontend_port'] : '';
        $domain = $c['domain'];
        $base = $c['public_url'] ?: ($domain ? $scheme.$domain.$frontPort : rtrim((string) config('app.url'), '/'));
        $host = in_array($domain, ['', 'localhost', '127.0.0.1'], true) ? 'localhost' : $domain;

        $subdomainUrl = $domain ? $scheme.$this->slug.'.'.$domain.$frontPort : null;
        $customUrl = $this->custom_domain && $this->custom_domain_verified_at ? $scheme.$this->custom_domain.$frontPort : null;
        $pathUrl = $base.'/n/'.$this->slug;

        return [
            // the address to share: own domain > subdomain > path
            'url' => $customUrl ?? $subdomainUrl ?? $pathUrl,
            'path_url' => $pathUrl,
            'subdomain' => $domain ? $this->slug.'.'.$domain : null,
            'subdomain_url' => $subdomainUrl,
            'port' => $c['ports_enabled'] ? $this->port : null,
            'port_url' => $this->port && $c['ports_enabled'] ? $scheme.$host.':'.$this->port : null,
            'custom_domain' => $this->custom_domain,
            'custom_domain_verified' => (bool) $this->custom_domain_verified_at,
            // only a verified domain is served
            'custom_url' => $customUrl,
            'main_path' => '/n/'.$this->slug,
        ];
    }

    public function hasModule(string $module): bool
    {
        return in_array($module, $this->modules ?? [], true);
    }

    public function getTypeInfoAttribute(): array
    {
        $t = config('business_types.'.$this->type, []);

        return [
            'label' => $t['label'] ?? $this->type,
            'icon' => $t['icon'] ?? '🏪',
            'color' => $t['color'] ?? '#334155',
            'kitchen_label' => $t['kitchen_label'] ?? 'Cocina',
        ];
    }
}
