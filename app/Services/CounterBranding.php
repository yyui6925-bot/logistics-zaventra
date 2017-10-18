<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

final class CounterBranding
{
    public static function logo(array $profile = []): ?string
    {
        $custom = $profile['logo'] ?? null;
        if ($custom && preg_match('/\Acounter-logos\/\d+\/[a-f0-9]{64}\.(png|jpg)\z/', $custom, $matches)) {
            $disk = Storage::disk('local');
            if ($disk->exists($custom)) {
                return 'data:image/'.($matches[1] === 'png' ? 'png' : 'jpeg').';base64,'.base64_encode($disk->get($custom));
            }
        }
        if (is_file(public_path('zaventra-logo.jpg'))) {
            return 'data:image/jpeg;base64,'.base64_encode(file_get_contents(public_path('zaventra-logo.jpg')));
        }

        return null;
    }
}
