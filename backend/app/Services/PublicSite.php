<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Tenant\Category;
use App\Models\Tenant\Product;
use Illuminate\Support\Facades\DB;

/**
 * The public page of a business (menu, drink list, catalog…).
 *
 * The design is stored as JSON in the business' own database (settings.site),
 * while the products come live from its catalog: when a product changes price,
 * runs out of stock or is deactivated, the page changes too.
 */
class PublicSite
{
    public const TEMPLATES = ['clasica', 'elegante', 'fresca', 'nocturna', 'moderna', 'minimal'];

    public const FONTS = ['sans', 'serif', 'rounded', 'mono'];

    /** Colors each template starts with (primary, background, text). */
    public const PALETTES = [
        'clasica' => ['#92400e', '#fdf8f1', '#292524'],
        'elegante' => ['#7f1d1d', '#faf7f2', '#1c1917'],
        'fresca' => ['#15803d', '#f0fdf4', '#14532d'],
        'nocturna' => ['#a855f7', '#0f0a1a', '#f5f3ff'],
        'moderna' => ['#1d4ed8', '#f8fafc', '#0f172a'],
        'minimal' => ['#111827', '#ffffff', '#111827'],
    ];

    public function defaults(Business $business): array
    {
        $type = config('business_types.'.$business->type, []);
        $site = $type['site'] ?? [];
        $template = $site['template'] ?? 'moderna';
        [$primary, $background, $text] = self::PALETTES[$template];

        return [
            'published' => true,
            'template' => $template,
            'layout' => 'grid',
            'font' => $template === 'elegante' ? 'serif' : 'sans',
            'colors' => ['primary' => $primary, 'background' => $background, 'text' => $text],
            'title' => $business->name,
            'tagline' => $site['tagline'] ?? '',
            'about' => '',
            'heading' => $site['heading'] ?? 'Productos',
            'logo' => $type['icon'] ?? '🏪',
            'cover_url' => '',
            'show_prices' => true,
            'show_images' => true,
            'show_descriptions' => true,
            'show_unavailable' => true,
            'hidden_categories' => [],
            'hidden_products' => [],
            'featured' => [],
            'cta' => ['label' => $site['cta'] ?? 'Contáctanos', 'url' => ''],
            'contact' => [
                'address' => '', 'phone' => '', 'whatsapp' => '', 'email' => '', 'hours' => '',
                'instagram' => '', 'facebook' => '', 'maps_url' => '',
            ],
        ];
    }

    /** Saved design merged over the defaults (new options get their default). */
    public function config(Business $business): array
    {
        $saved = app(TenantManager::class)->settings()->where('key', 'site')->value('value');

        return array_replace_recursive($this->defaults($business), $saved ? (json_decode($saved, true) ?: []) : []);
    }

    public function save(array $site): void
    {
        DB::connection(TenantManager::CONNECTION)->table('settings')->updateOrInsert(
            ['business_id' => app(TenantManager::class)->currentId(), 'key' => 'site'],
            ['value' => json_encode($site, JSON_UNESCAPED_UNICODE)],
        );
    }

    /**
     * Catalog grouped by category, with every active product. The visibility
     * options (hidden, unavailable…) are applied by the page itself, so the
     * editor can preview changes before saving; public() filters for real.
     */
    public function catalog(): array
    {
        $products = Product::where('active', true)->where('is_ingredient', false)->orderBy('name')
            ->get(['id', 'category_id', 'name', 'price', 'stock', 'track_stock', 'description', 'image_url']);

        $categories = Category::orderBy('position')->orderBy('name')->get(['id', 'name', 'color'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'color' => $c->color, 'products' => []])
            ->keyBy('id')->all();
        $categories[0] = ['id' => 0, 'name' => 'Otros', 'color' => '#64748b', 'products' => []];

        foreach ($products as $p) {
            $categories[$p->category_id && isset($categories[$p->category_id]) ? $p->category_id : 0]['products'][] = [
                'id' => $p->id,
                'name' => $p->name,
                'price' => $p->price,
                'description' => $p->description,
                'image_url' => $p->image_url,
                'available' => ! $p->track_stock || $p->stock > 0,
            ];
        }

        return array_values(array_filter($categories, fn ($c) => count($c['products']) > 0));
    }

    /** What visitors receive: only what the owner chose to show. */
    public function public(Business $business): array
    {
        $site = $this->config($business);
        $hiddenCats = array_map('intval', $site['hidden_categories']);
        $hiddenProducts = array_map('intval', $site['hidden_products']);

        $categories = [];
        foreach ($this->catalog() as $cat) {
            if (in_array($cat['id'], $hiddenCats, true)) {
                continue;
            }
            $cat['products'] = array_values(array_filter($cat['products'], fn ($p) => ! in_array($p['id'], $hiddenProducts, true)
                && ($site['show_unavailable'] || $p['available'])));
            if (! $site['show_prices']) {
                $cat['products'] = array_map(fn ($p) => [...$p, 'price' => null], $cat['products']);
            }
            if ($cat['products']) {
                $categories[] = $cat;
            }
        }

        unset($site['hidden_categories'], $site['hidden_products']);

        return ['business' => $this->businessInfo($business), 'site' => $site, 'categories' => $categories];
    }

    public function businessInfo(Business $business): array
    {
        return [
            'name' => $business->name,
            'slug' => $business->slug,
            'type' => $business->type,
            'type_info' => $business->type_info,
            'currency' => $business->currency,
        ];
    }
}
