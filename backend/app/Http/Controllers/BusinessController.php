<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class BusinessController extends Controller
{
    public const ROLES = ['owner', 'admin', 'cajero', 'mesero', 'cocina'];

    /** Subdomains the platform keeps for itself: no business can take them. */
    public const RESERVED_SLUGS = [
        'www', 'api', 'app', 'admin', 'administrador', 'panel', 'portal', 'mail', 'email', 'smtp', 'imap', 'pop',
        'ftp', 'ns', 'ns1', 'ns2', 'dns', 'mx', 'static', 'cdn', 'assets', 'media', 'img', 'files', 'status',
        'help', 'ayuda', 'soporte', 'support', 'docs', 'blog', 'dev', 'test', 'staging', 'demo', 'login',
        'acceso', 'registro', 'cuenta', 'account', 'billing', 'pagos', 'gesteproduc', 'localhost',
    ];

    public function __construct(private TenantManager $tenants) {}

    /** Catalog of business types for the creation wizard. */
    public function types()
    {
        return collect(config('business_types'))->map(fn ($t, $key) => [
            'key' => $key,
            'label' => $t['label'],
            'description' => $t['description'],
            'icon' => $t['icon'],
            'color' => $t['color'],
            'modules' => $t['modules'],
        ])->values();
    }

    public function index(Request $request)
    {
        return $request->user()->businesses()->orderBy('name')->get()
            ->map(fn (Business $b) => $this->present($b));
    }

    public function show(Request $request, Business $business)
    {
        $member = $business->users()->where('users.id', $request->user()->id)->first();
        abort_unless($member, 403);

        return $this->present($business, $member->pivot->role);
    }

    /** Creates the business, allocates its dedicated DB and provisions the type's modules. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'type' => ['required', Rule::in(array_keys(config('business_types')))],
            'currency' => 'nullable|string|max:8',
            'demo_data' => 'boolean',
        ]);

        $max = config('tenancy.max_per_user');
        abort_if($max > 0 && $request->user()->ownedBusinesses()->count() >= $max, 422,
            "Alcanzaste el máximo de {$max} negocios por cuenta.");

        $driver = config('tenancy.driver');
        $slug = $this->uniqueSlug($data['name']);

        // one owner database is created / dropped at a time (creating vs deleting the last business)
        return Cache::lock('owner-db-'.$request->user()->id, 120)->block(20, fn () => $this->storeLocked($request, $data, $driver, $slug));
    }

    private function storeLocked(Request $request, array $data, string $driver, string $slug)
    {
        $business = DB::transaction(function () use ($data, $driver, $slug, $request) {
            $business = Business::create([
                'name' => $data['name'],
                'slug' => $slug,
                'type' => $data['type'],
                'db_driver' => $request->user()->db_driver ?? $driver,
                'modules' => config('business_types.'.$data['type'].'.modules'),
                'currency' => $data['currency'] ?? 'USD',
                'status' => 'provisioning',
                'owner_id' => $request->user()->id,
                'port' => Business::nextPort(),
            ]);
            $business->users()->attach($request->user()->id, ['role' => 'owner']);

            return $business;
        });

        try {
            $this->tenants->provision($business, $data['demo_data'] ?? true);
            $business->update(['status' => 'active']);
        } catch (Throwable $e) {
            report($e);
            try {
                $this->tenants->release($business);
            } catch (Throwable) {
            }
            $business->delete();

            // the real cause goes to the log; details only in debug mode
            return response()->json(['message' => 'No se pudo preparar la base de datos del negocio.'
                .(config('app.debug') ? ' '.$e->getMessage() : ' Inténtalo de nuevo o contacta al soporte.')], 500);
        }

        return response()->json($this->present($business->fresh(), 'owner'), 201);
    }

    public function update(Request $request, Business $business)
    {
        $this->authorizeRole($request, $business, ['owner', 'admin']);
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'currency' => 'sometimes|string|max:8',
            'custom_domain' => ['sometimes', 'nullable', 'string', 'max:190', 'regex:/^(?!-)[a-z0-9-]{1,63}(\.(?!-)[a-z0-9-]{1,63})+$/i'],
        ], ['custom_domain.regex' => 'Escribe solo el dominio, por ejemplo: micafe.com']);

        if (array_key_exists('custom_domain', $data)) {
            $domain = $data['custom_domain'] ? strtolower(trim($data['custom_domain'], " .\t\n")) : null;
            $main = strtolower((string) config('portal.domain'));
            abort_if($domain && $main !== '' && ($domain === $main || str_ends_with($domain, '.'.$main)), 422,
                'Ese dominio pertenece a GesteProduc; tu negocio ya tiene su subdominio.');
            abort_if($domain && Business::where('custom_domain', $domain)->whereNotNull('custom_domain_verified_at')
                ->where('id', '!=', $business->id)->exists(), 422, 'Ese dominio ya está en uso por otro negocio.');

            if ($domain !== $business->custom_domain) {
                // a new domain must prove ownership again
                $data['custom_domain'] = $domain;
                $data['custom_domain_token'] = $domain ? Str::random(32) : null;
                $data['custom_domain_verified_at'] = $domain && ! config('portal.verify_domains') ? now() : null;
            } else {
                unset($data['custom_domain']);
            }
        }
        $business->update($data);

        return $this->present($business);
    }

    /**
     * Checks the DNS TXT record that proves the owner controls the domain:
     *   _gesteproduc.micafe.com  TXT  "gesteproduc-verify=<token>"
     * Once verified, the domain serves this business (and gets HTTPS), and is
     * released from any other business that had only claimed it.
     */
    public function verifyDomain(Request $request, Business $business)
    {
        $this->authorizeRole($request, $business, ['owner', 'admin']);
        abort_unless($business->custom_domain, 422, 'Primero escribe el dominio.');

        if (! $business->custom_domain_verified_at) {
            $expected = 'gesteproduc-verify='.$business->custom_domain_token;
            $records = @dns_get_record('_gesteproduc.'.$business->custom_domain, DNS_TXT) ?: [];
            $found = collect($records)->contains(fn ($r) => trim($r['txt'] ?? '') === $expected);
            abort_unless($found, 422, 'Aún no encontramos el registro TXT. Los cambios de DNS pueden tardar hasta unas horas en propagarse.');

            DB::transaction(function () use ($business) {
                Business::where('custom_domain', $business->custom_domain)->where('id', '!=', $business->id)
                    ->update(['custom_domain' => null, 'custom_domain_token' => null, 'custom_domain_verified_at' => null]);
                $business->update(['custom_domain_verified_at' => now()]);
            });
        }

        return $this->present($business->fresh());
    }

    public function destroy(Request $request, Business $business)
    {
        abort_unless($business->owner_id === $request->user()->id, 403, 'Solo el dueño puede eliminar el negocio.');
        Cache::lock('owner-db-'.$business->owner_id, 120)->block(20, function () use ($business) {
            $this->tenants->release($business->load('owner'));
            foreach ($business->staff as $staff) {
                $staff->tokens()->delete();
            }
            $business->delete(); // staff accounts are removed in cascade
        });

        return response()->noContent();
    }

    // ---- Staff -----------------------------------------------------------

    public function members(Request $request, Business $business)
    {
        $this->authorizeRole($request, $business, ['owner', 'admin']);

        return $business->users()->get()->map(fn (User $u) => $this->presentMember($u, $u->pivot->role));
    }

    /**
     * Adds someone to the team:
     *  - kind "staff" (default): creates a worker account that belongs only to
     *    this business; it signs in with username + password at the business'
     *    own address and cannot create businesses or open others.
     *  - kind "account": links an existing GesteProduc account (by email),
     *    e.g. a partner who also manages other businesses.
     */
    public function addMember(Request $request, Business $business)
    {
        $this->authorizeRole($request, $business, ['owner', 'admin']);
        if (is_string($request->input('username'))) {
            $request->merge(['username' => strtolower(trim($request->input('username')))]);
        }
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower(trim($request->input('email')))]);
        }
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(['staff', 'account'])],
            'name' => 'required_unless:kind,account|nullable|string|max:120',
            'username' => [
                'required_unless:kind,account', 'nullable', 'string', 'min:3', 'max:60', 'regex:/^[a-zA-Z0-9._-]+$/',
                Rule::unique('users', 'username')->where('business_id', $business->id),
            ],
            'email' => 'required_if:kind,account|nullable|email|max:190',
            'password' => 'required_unless:kind,account|nullable|string|min:8',
            'role' => ['required', Rule::in(['admin', 'cajero', 'mesero', 'cocina'])],
        ], [
            'username.regex' => 'El usuario solo puede tener letras, números, punto, guion y guion bajo.',
            'username.unique' => 'Ya existe un trabajador con ese usuario en este negocio.',
        ]);

        // only the owner names administrators: otherwise an admin could create a second admin to settle their own debts
        abort_if($data['role'] === 'admin' && $this->roleOf($request, $business) !== 'owner', 403, 'Solo el dueño puede agregar administradores.');

        if (($data['kind'] ?? 'staff') === 'account') {
            $user = User::whereNull('business_id')->where('email', $data['email'])->first();
            abort_unless(!$user, 422, 'No existe una cuenta GesteProduc con ese correo. Crea un trabajador en su lugar.');
        } else {
            $user = User::create([
                'name' => $data['name'],
                'username' => strtolower($data['username']),
                'business_id' => $business->id,
                'password' => Hash::make($data['password']),
            ]);
        }
        $business->users()->syncWithoutDetaching([$user->id => ['role' => $data['role']]]);

        return response()->json($this->presentMember($user, $data['role']), 201);
    }

    /** Change role, name or password of a team member. */
    public function updateMember(Request $request, Business $business, int $userId)
    {
        $this->authorizeRole($request, $business, ['owner', 'admin']);
        abort_if($userId === $business->owner_id, 422, 'No se puede modificar al dueño.');
        $user = $business->users()->where('users.id', $userId)->firstOrFail();
        $data = $request->validate([
            'role' => ['sometimes', Rule::in(['admin', 'cajero', 'mesero', 'cocina'])],
            'name' => 'sometimes|string|max:120',
            'password' => 'sometimes|nullable|string|min:8',
        ]);

        abort_if(($user->pivot->role === 'admin' || ($data['role'] ?? null) === 'admin') && $this->roleOf($request, $business) !== 'owner', 403,
            'Solo el dueño puede cambiar a un administrador.');

        if (isset($data['role'])) {
            $business->users()->updateExistingPivot($user->id, ['role' => $data['role']]);
        }
        // name and password only for this business' own staff
        if ($user->isStaff() && (int) $user->business_id === (int) $business->id) {
            if (isset($data['name'])) {
                $user->name = $data['name'];
            }
            if (! empty($data['password'])) {
                $user->password = Hash::make($data['password']);
                $user->tokens()->delete(); // close their open sessions
            }
            $user->save();
        }

        return $this->presentMember($user->fresh(), $data['role'] ?? $user->pivot->role);
    }

    public function removeMember(Request $request, Business $business, int $userId)
    {
        $this->authorizeRole($request, $business, ['owner', 'admin']);
        abort_if($userId === $business->owner_id, 422, 'No se puede quitar al dueño.');
        $user = User::findOrFail($userId);
        $member = $business->users()->where('users.id', $userId)->firstOrFail();
        abort_if($member->pivot->role === 'admin' && $this->roleOf($request, $business) !== 'owner', 403, 'Solo el dueño puede quitar a un administrador.');

        // a worker with open debts cannot disappear: the debt would lose its debtor
        $this->tenants->connect($business);
        abort_if(\App\Models\Tenant\StaffDebt::where('user_id', $userId)->whereIn('status', \App\Models\Tenant\StaffDebt::OPEN)->exists(), 422,
            'Este trabajador tiene deudas pendientes. Debe saldarlas antes de quitarlo del equipo.');

        $business->users()->detach($userId);

        if ($user->isStaff() && (int) $user->business_id === (int) $business->id) {
            $user->tokens()->delete();
            $user->delete();
        }

        return response()->noContent();
    }

    // ---- Owner overview (notices for the main page) -----------------------

    /** Per business: today's sales and things that need attention. */
    public function overview(Request $request)
    {
        $result = [];
        foreach ($request->user()->businesses()->orderBy('name')->get() as $b) {
            $item = ['slug' => $b->slug, 'notices' => []];
            if (! in_array($b->pivot->role, ['owner', 'admin'], true) || $b->status !== 'active') {
                $result[] = $item;
                continue;
            }
            try {
                $this->tenants->connect($b);
                $db = DB::connection(TenantManager::CONNECTION);
                // the owner's database also holds the owner's other businesses: always filter
                $t = fn (string $table) => $db->table($table)->where('business_id', $b->id);
                $today = now()->startOfDay();
                $paid = $t('orders')->where('status', 'paid')->where('paid_at', '>=', $today);
                $item['sales_today'] = round((float) (clone $paid)->sum('total'), 2);
                $item['orders_today'] = (clone $paid)->count();

                $low = $t('products')->where('active', true)->where('track_stock', true)->whereColumn('stock', '<=', 'min_stock')->count();
                if ($low) {
                    $item['notices'][] = ['level' => 'warn', 'text' => "$low producto(s) con stock bajo", 'to' => 'inventory'];
                }
                $openCash = $t('cash_sessions')->whereNull('closed_at')->where('opened_at', '<', $today)->exists();
                if ($openCash) {
                    $item['notices'][] = ['level' => 'warn', 'text' => 'Hay una caja abierta desde un día anterior', 'to' => 'cash'];
                }
                if ($b->hasModule('reservations')) {
                    $res = $t('reservations')->whereDate('reserved_at', $today->toDateString())
                        ->whereNotIn('status', ['cancelled', 'no_show'])->count();
                    if ($res) {
                        $item['notices'][] = ['level' => 'info', 'text' => "$res reservación(es) para hoy", 'to' => 'reservations'];
                    }
                }
                if (\Illuminate\Support\Facades\Schema::connection(TenantManager::CONNECTION)->hasTable('shift_findings')) {
                    $review = $t('shift_findings')->where('status', 'pending')->count();
                    if ($review) {
                        $item['notices'][] = ['level' => 'warn', 'text' => "$review caso(s) de cierre de turno por revisar", 'to' => 'debts'];
                    }
                }
                if (\Illuminate\Support\Facades\Schema::connection(TenantManager::CONNECTION)->hasTable('staff_debts')) {
                    $overdue = $t('staff_debts')->whereIn('status', ['open', 'recovery_reported'])->whereNotNull('due_at')->where('due_at', '<', now())->count();
                    if ($overdue) {
                        $item['notices'][] = ['level' => 'danger', 'text' => "$overdue deuda(s) del personal con plazo de devolución vencido", 'to' => 'debts'];
                    }
                }
                $site = $t('settings')->where('key', 'site')->value('value');
                if (! $site) {
                    $item['notices'][] = ['level' => 'info', 'text' => 'Personaliza el diseño de tu página pública', 'to' => 'site'];
                }
                if (! $b->staff()->exists() && $b->users()->count() === 1) {
                    $item['notices'][] = ['level' => 'info', 'text' => 'Crea las cuentas de tus trabajadores', 'to' => 'settings'];
                }
            } catch (Throwable $e) {
                $item['notices'][] = ['level' => 'danger', 'text' => 'No se pudo abrir la base de datos del negocio', 'to' => null];
            }
            $result[] = $item;
        }

        return $result;
    }

    // ---- helpers ---------------------------------------------------------

    private function present(Business $b, ?string $role = null): array
    {
        return [
            'id' => $b->id,
            'name' => $b->name,
            'slug' => $b->slug,
            'type' => $b->type,
            'type_info' => $b->type_info,
            'modules' => $b->modules,
            'currency' => $b->currency,
            'status' => $b->status,
            'db_driver' => $b->db_driver,
            'portal' => $b->portal,
            'domain' => $b->custom_domain ? [
                'name' => $b->custom_domain,
                'verified' => (bool) $b->custom_domain_verified_at,
                'txt_name' => '_gesteproduc.'.$b->custom_domain,
                'txt_value' => 'gesteproduc-verify='.$b->custom_domain_token,
                'server_ip' => config('portal.server_ip') ?: null,
                'cname_target' => config('portal.domain') ?: parse_url((string) config('portal.public_url'), PHP_URL_HOST),
            ] : null,
            'role' => $role ?? $b->pivot?->role,
            'created_at' => $b->created_at,
        ];
    }

    private function presentMember(User $u, ?string $role): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'username' => $u->username,
            'kind' => $u->isStaff() ? 'staff' : 'account',
            'role' => $role,
        ];
    }

    private function roleOf(Request $request, Business $business): ?string
    {
        return $business->users()->where('users.id', $request->user()->id)->first()?->pivot->role;
    }

    private function authorizeRole(Request $request, Business $business, array $roles): void
    {
        $member = $business->users()->where('users.id', $request->user()->id)->first();
        abort_unless($member && in_array($member->pivot->role, $roles, true), 403);
    }

    private function uniqueSlug(string $name): string
    {
        // a DNS label is at most 63 characters; leave room for "-NN"
        $base = trim(substr(Str::slug($name) ?: 'negocio', 0, 50), '-') ?: 'negocio';
        if (in_array($base, self::RESERVED_SLUGS, true)) {
            $base .= '-negocio';
        }
        $slug = $base;
        $i = 2;
        while (Business::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
