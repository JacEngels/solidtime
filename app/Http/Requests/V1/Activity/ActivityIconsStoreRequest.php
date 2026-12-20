<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Activity;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Activity\ActivityIcon;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;

class ActivityIconsStoreRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            'icons' => ['required', 'array', 'min:1', 'max:50'],
            // "app" for the icon of an app, "domain" for the favicon of a website
            'icons.*.kind' => ['required', 'string', 'in:'.ActivityIcon::KIND_APP.','.ActivityIcon::KIND_DOMAIN],
            // Name of the app or domain
            'icons.*.name' => ['required', 'string', 'max:255'],
            // Image as base64 data URL (PNG, JPEG, WebP, GIF, ICO or SVG), at most about 150 KB
            'icons.*.icon' => [
                'required',
                'string',
                'max:200000',
                'regex:/^data:image\/(png|jpeg|webp|gif|x-icon|vnd\.microsoft\.icon|svg\+xml);base64,[A-Za-z0-9+\/=]+$/',
            ],
        ];
    }

    /**
     * @return array<int, array{kind: string, name: string, icon: string}>
     */
    public function getIcons(): array
    {
        /** @var array<int, array{kind: string, name: string, icon: string}> $icons */
        $icons = $this->validated('icons');

        return $icons;
    }
}
