<?php

namespace App\Http\Controllers\ServiceWebsites;

use App\Models\Machine;
use App\Support\Edition;
use App\Support\ServiceWebsites\WebsiteAddress;
use App\Support\ServiceWebsites\WebsiteReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

final class WebsiteReportController
{
    public function __invoke(Request $request, string $uid): Response
    {
        abort_unless(Edition::selfHosted(), 404);
        $body = $request->getContent();
        // Leave the original 64 KiB route budget available alongside local icons.
        abort_if(strlen($body) > 65536 + 262144, 413);
        $machine = Machine::where('uid', $uid)->first();
        abort_unless($machine && hash_equals(
            hash_hmac('sha256', $body, WebsiteReport::signingKey($machine)),
            (string) $request->header('X-Website-Signature'),
        ), 403);

        // Validate only the signed body, never query string parameters.
        $data = Validator::make($request->json()->all(), [
            'at' => ['required', 'integer'],
            'routes' => ['present', 'array', 'list', 'max:256'],
            'routes.*' => ['array:container,url,via,icon'],
            'routes.*.container' => ['required', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_.-]+$/D'],
            'routes.*.url' => ['required', 'string', 'max:1024', 'not_regex:/[?#]/'],
            'routes.*.via' => ['required', 'in:docker,tailscale,cloudflare'],
            'routes.*.icon' => ['sometimes', 'string', 'max:87384'],
        ])->validate();
        abort_if(abs(now()->timestamp - $data['at']) > 120, 403);
        foreach ($data['routes'] as $route) {
            abort_if(WebsiteAddress::parse($route['url']) === null, 422);
        }
        WebsiteReport::replace($machine, (int) $data['at'], $data['routes']);

        return response()->noContent();
    }
}
