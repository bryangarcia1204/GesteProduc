<?php

namespace App\Http\Controllers\Tenant;

use App\Services\PublicSite;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Designer of the public page (owner / admin). */
class SiteController extends TenantController
{
    public function __construct(private PublicSite $site) {}

    /** Saved design + the whole catalog, so the editor can preview live. */
    public function show(Request $request)
    {
        $business = $this->business($request);

        return [
            'business' => $this->site->businessInfo($business),
            'site' => $this->site->config($business),
            'defaults' => $this->site->defaults($business),
            'palettes' => PublicSite::PALETTES,
            'categories' => $this->site->catalog(),
            'portal' => $business->portal,
        ];
    }

    public function update(Request $request)
    {
        $url = ['nullable', 'string', 'max:500', 'regex:#^https?://#i'];
        $color = ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $text = 'nullable|string|max:190';

        $data = $request->validate([
            'published' => 'required|boolean',
            'template' => ['required', Rule::in(PublicSite::TEMPLATES)],
            'layout' => ['required', Rule::in(['grid', 'list'])],
            'font' => ['required', Rule::in(PublicSite::FONTS)],
            'colors.primary' => $color,
            'colors.background' => $color,
            'colors.text' => $color,
            'title' => 'required|string|max:120',
            'tagline' => $text,
            'about' => 'nullable|string|max:2000',
            'heading' => 'required|string|max:80',
            'logo' => 'nullable|string|max:500',
            'cover_url' => $url,
            'show_prices' => 'required|boolean',
            'show_images' => 'required|boolean',
            'show_descriptions' => 'required|boolean',
            'show_unavailable' => 'required|boolean',
            'hidden_categories' => 'array',
            'hidden_categories.*' => 'integer',
            'hidden_products' => 'array',
            'hidden_products.*' => 'integer',
            'featured' => 'array|max:12',
            'featured.*' => 'integer',
            'cta.label' => 'nullable|string|max:60',
            'cta.url' => ['nullable', 'string', 'max:500', 'regex:#^(https?://|tel:|mailto:)#i'],
            'contact.address' => $text,
            'contact.phone' => 'nullable|string|max:40',
            'contact.whatsapp' => 'nullable|string|max:40',
            'contact.email' => 'nullable|email|max:190',
            'contact.hours' => 'nullable|string|max:300',
            'contact.instagram' => $url,
            'contact.facebook' => $url,
            'contact.maps_url' => $url,
        ]);

        // The logo is either a short text/emoji or an image URL
        if (! empty($data['logo']) && mb_strlen($data['logo']) > 8 && ! preg_match('#^https?://#i', $data['logo'])) {
            return response()->json(['message' => 'El logo debe ser un emoji o la URL de una imagen (https://…).'], 422);
        }

        $site = array_replace_recursive($this->site->defaults($this->business($request)), $data);
        $this->site->save($site);

        return $site;
    }
}
