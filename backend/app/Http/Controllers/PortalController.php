<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\User;
use App\Services\PublicSite;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Public side of every business: resolves which business an address belongs
 * to, serves its public page and signs its staff in.
 */
class PortalController extends Controller
{
    public function __construct(private TenantManager $tenants, private PublicSite $site) {}

    /**
     * Which business does this address belong to?
     *  ?slug=la-esquina (address /n/la-esquina)              → path
     *  la-esquina.localhost:5173 / la-esquina.gesteproduc.com → subdomain
     *  mi-cafe.com                                           → custom domain
     *  192.168.1.10:5203 / localhost:5203                    → dedicated port
     *  anything else                                         → main platform
     */
    public function resolve(Request $request)
    {
        $request->validate([
            'host' => 'required_without:slug|nullable|string|max:255',
            'slug' => 'nullable|string|max:80',
        ]);
        // path mode (/n/{slug}): the address does not identify the business, the path does
        $business = $request->filled('slug')
            ? Business::where('slug', strtolower($request->string('slug')))->where('status', 'active')->first()
            : $this->businessForHost(strtolower($request->string('host')));

        if ($request->filled('slug') && ! $business) {
            abort(404, 'Negocio no encontrado.');
        }

        if (! $business) {
            return ['mode' => 'main'];
        }

        return ['mode' => 'business', 'business' => $this->site->businessInfo($business) + ['portal' => $business->portal]];
    }

    /**
     * Ports to open locally (used by frontend/portals.mjs). It lists every
     * business, so it is only answered to this same machine or to whoever
     * sends the PORTALS_TOKEN.
     */
    public function ports(Request $request)
    {
        $token = (string) config('portal.ports_token');
        $local = in_array($request->ip(), ['127.0.0.1', '::1'], true) && ! $request->headers->has('X-Forwarded-For');
        abort_unless($local || ($token !== '' && hash_equals($token, (string) $request->header('X-Portals-Token'))), 404);

        return Business::where('status', 'active')->whereNotNull('port')->orderBy('port')->get(['slug', 'port'])
            ->map(fn (Business $b) => ['slug' => $b->slug, 'port' => $b->port]);
    }

    /** Public page: design + live catalog. */
    public function page(Business $business)
    {
        abort_unless($business->status === 'active', 404);
        $this->tenants->connect($business);
        $data = $this->site->public($business);
        abort_unless($data['site']['published'], 404, 'Esta página no está publicada.');

        return $data;
    }

    /**
     * Sign-in at the business' own address. Accepts:
     *  - a staff account of this business (username), or
     *  - a GesteProduc account (email) that is a member of this business.
     */
    public function login(Request $request, Business $business)
    {
        $data = $request->validate([
            'login' => 'required|string|max:190',
            'password' => 'required|string',
        ]);
        $login = strtolower(trim($data['login']));

        $user = User::where('business_id', $business->id)->where('username', $login)->first()
            ?? User::whereNull('business_id')->where('email', $login)
                ->whereHas('businesses', fn ($q) => $q->where('businesses.id', $business->id))->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['login' => 'Usuario o contraseña incorrectos.']);
        }
        abort_unless($business->status === 'active', 409, 'El negocio no está activo.');

        return [
            'user' => $user,
            'token' => $user->createToken('portal:'.$business->slug)->plainTextToken,
        ];
    }

    private function businessForHost(string $host): ?Business
    {
        [$hostname, $port] = array_pad(explode(':', $host, 2), 2, null);
        $domain = strtolower((string) config('portal.domain'));

        try {
            if ($domain !== '' && str_ends_with($hostname, '.'.$domain)) {
                $sub = substr($hostname, 0, -strlen('.'.$domain));
                if ($sub !== '' && ! str_contains($sub, '.') && $sub !== 'www') {
                    return Business::where('slug', $sub)->where('status', 'active')->first();
                }
            }

            $custom = Business::where('custom_domain', $hostname);
            if (config('portal.verify_domains')) {
                $custom->whereNotNull('custom_domain_verified_at');
            }
            if ($b = $custom->first()) {
                return $b;
            }

            if (config('portal.ports_enabled') && $port && ctype_digit($port) && (int) $port !== (int) config('portal.frontend_port')) {
                return Business::where('port', (int) $port)->where('status', 'active')->first();
            }
        } catch (Throwable) {
        }

        return null;
    }
}
