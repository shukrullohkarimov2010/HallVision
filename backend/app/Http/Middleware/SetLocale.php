<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Sets the app locale from Accept-Language (ru|tg|en), then the user's locale, then the default. */
class SetLocale
{
    public const SUPPORTED = ['ru', 'tg', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale($this->resolve($request));

        return $next($request);
    }

    private function resolve(Request $request): string
    {
        $header = (string) $request->header('Accept-Language', '');
        foreach (explode(',', $header) as $part) {
            $lang = strtolower(substr(trim(explode(';', $part)[0]), 0, 2));
            if (in_array($lang, self::SUPPORTED, true)) {
                return $lang;
            }
        }

        $userLocale = $request->user()?->locale;
        if (in_array($userLocale, self::SUPPORTED, true)) {
            return $userLocale;
        }

        // app()->setLocale() overwrites config('app.locale'), so the default lives in its own key.
        return config('hallvision.default_locale');
    }
}
