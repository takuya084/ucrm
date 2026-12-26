<?php

$app = require __DIR__.'/bootstrap.php';
$request = \Illuminate\Http\Request::capture();
// Freeze only the synthetic board action, inside the normal authenticated
// session. Cookies, CSRF, login and the other browser tests keep their real clock.
final class DecemberBoardClock
{
    public function handle($request, $next)
    {
        $instant = match ($request->header('X-Fixture-Billing-Day')) {
            'review' => '2026-12-12 14:00:00',
            'before' => '2026-12-31 23:59:59',
            'after' => '2027-01-01 00:00:00',
            default => null,
        };
        if (!$instant) return $next($request);
        try {
            \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse($instant, 'Asia/Tokyo'));
            return $next($request);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }
}
if ($request->hasHeader('X-Fixture-Billing-Day')) {
    $app['router']->getRoutes()->getByName('billing.workflow.index')->middleware(DecemberBoardClock::class);
}
$path = $request->getPathInfo();
// Only built assets and fixed public image filenames; never return arbitrary files.
if (preg_match('~^/(picturebook/(?:walk|tools|reading|title)\.webp|build/assets/[A-Za-z0-9_.-]+\.(?:js|css)|[A-Za-z0-9_-]+\.(?:png|ico|svg))$~D', $path)) {
    $file = __DIR__.'/../public'.$path;
    if (is_file($file) && !is_link($file)) {
        header('Content-Type: '.match (pathinfo($file, PATHINFO_EXTENSION)) {
            'js'=>'application/javascript', 'css'=>'text/css',
            'webp'=>'image/webp', 'png'=>'image/png', 'svg'=>'image/svg+xml', default=>'image/x-icon',
        });
        readfile($file);
        return;
    }
}
$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
