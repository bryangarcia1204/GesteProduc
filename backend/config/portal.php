<?php

/*
|--------------------------------------------------------------------------
| Business addresses (portals)
|--------------------------------------------------------------------------
| GesteProduc itself lives on the main address. Every business gets:
|  - a path:       {public_url}/n/{slug}      always (e.g. on Railway without
|                                              a domain: https://x.up.railway.app/n/la-esquina)
|  - a subdomain:  {slug}.{domain}            only if PORTAL_DOMAIN is set
|                                              (local: la-esquina.localhost:5173)
|  - a local port: http://<server-ip>:{port}  served by frontend/portals.mjs,
|                                              handy for a LAN without DNS
|  - optionally a domain of its own (custom_domain), pointed to this server.
| At that address the public page (menu / catalog) is shown and the staff of
| that business signs in. Staff accounts cannot sign in anywhere else.
*/

return [
    // Own domain of the platform. Businesses live at {slug}.{domain}.
    // Empty = no subdomains (e.g. Railway without a domain): only /n/{slug}.
    'domain' => env('PORTAL_DOMAIN', ''),

    // Public address of the web app. On Railway it is taken from
    // RAILWAY_PUBLIC_DOMAIN automatically.
    'public_url' => rtrim((string) (env('PORTAL_PUBLIC_URL')
        ?: (env('RAILWAY_PUBLIC_DOMAIN') ? 'https://'.env('RAILWAY_PUBLIC_DOMAIN') : '')), '/'),

    'scheme' => env('PORTAL_SCHEME', 'http'),

    // Port of the web frontend on the main domain (empty in production, 80/443)
    'frontend_port' => env('PORTAL_FRONTEND_PORT'),

    // First port handed out to businesses (one port per business)
    'port_start' => (int) env('PORTAL_PORT_START', 5201),

    // Port mode (http://<ip>:<port>) is meant for local networks. In production
    // with subdomains and custom domains it is usually turned off.
    'ports_enabled' => (bool) env('PORTAL_PORTS_ENABLED', false),

    // Shared secret so portals.mjs can list the ports from another machine
    'ports_token' => env('PORTALS_TOKEN', ''),

    // Public IP of the server, shown to owners so they can point their domain (A record)
    'server_ip' => env('PORTAL_SERVER_IP', ''),

    // Custom domains are served only after the DNS TXT check (keep true in production)
    'verify_domains' => (bool) env('PORTAL_VERIFY_DOMAINS', true),

    // Reverse proxies / load balancers in front of the app (comma separated IPs or *)
    'trusted_proxies' => env('TRUSTED_PROXIES', ''),
];
