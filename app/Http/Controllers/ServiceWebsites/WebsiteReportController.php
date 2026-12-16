<?php

namespace App\Http\Controllers\ServiceWebsites;

use App\Jobs\RefreshWebsiteIcon;
use App\Models\Machine;
use App\Support\Edition;
use App\Support\Machines\MachinePolicies;
use App\Support\ServiceWebsites\ServiceWebsites;
use App\Support\ServiceWebsites\WebsiteAddress;
use App\Support\ServiceWebsites\WebsiteReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

final class WebsiteReportController
{
    public function setup(Request $request): JsonResponse|Response
    {
        abort_unless(Edition::selfHosted(), 404);
        $claim = $request->getContent();
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $claim) === 1, 403);
        $machine = WebsiteReport::claim($claim);
        abort_unless($machine !== null, 403);
        if (! MachinePolicies::for($machine)->discovery) {
            return response()->noContent();
        }

        return response()->json([
            'endpoint' => rtrim((string) config('daemon.panel_url'), '/').'/api/website-reports/'.$machine->uid,
            'key' => WebsiteReport::signingKey($machine),
        ])->header('Cache-Control', 'no-store');
    }

    public function __invoke(Request $request, string $uid): Response
    {
        abort_unless(Edition::selfHosted(), 404);
        $body = $request->getContent();
        // Leave the original 64 KiB route budget available alongside local icons.
        abort_if(strlen($body) > 65536 + 262144, 413);
        $machine = Machine::where('uid', $uid)->whereNull('hosted_by')->whereNull('disconnected_at')->first();
        abort_unless($machine && hash_equals(
            hash_hmac('sha256', $body, WebsiteReport::signingKey($machine)),
            (string) $request->header('X-Website-Signature'),
        ), 403);

        // Validate only the signed body, never query string parameters.
        $data = Validator::make($request->json()->all(), [
            'at' => ['required', 'integer'],
            'routes' => ['present', 'array', 'list', 'max:256'],
            'routes.*' => ['array:container,port,title,url,via,icon'],
            'routes.*.container' => ['required_without:routes.*.port', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_.-]+$/D'],
            'routes.*.port' => ['integer', 'between:1,65535', 'prohibits:routes.*.container'],
            'routes.*.title' => ['string', 'max:80'],
            'routes.*.url' => ['required', 'string', 'max:1024', 'not_regex:/[?#]/'],
            'routes.*.via' => ['required', 'in:docker,tailscale,cloudflare'],
            'routes.*.icon' => ['sometimes', 'string', 'max:87384'],
        ])->validate();
        abort_if(abs(now()->timestamp - $data['at']) > 120, 403);
        if (! MachinePolicies::for($machine)->discovery) {
            WebsiteReport::replace($machine, (int) $data['at'], []);

            return response()->noContent();
        }
        foreach ($data['routes'] as $route) {
            abort_if(WebsiteAddress::parse($route['url']) === null, 422);
        }
        WebsiteReport::replace($machine, (int) $data['at'], $data['routes']);

        // Warm public icons even when nobody has opened the directory yet.
        $jobs = [];
        foreach ((new ServiceWebsites($machine))->directory() as $row) {
            if (! isset($row['link']['iconUrl']) && ($job = RefreshWebsiteIcon::forLink($row['link'])) !== null) {
                $jobs[$job->uniqueId()] = $job;
            }
        }
        RefreshWebsiteIcon::refreshDue($jobs);

        // Older collectors only understand 204. Offer this image's bundled file
        // to versioned clients, binding its signature to this specific report.
        $version = $request->header('X-Website-Collector');
        if (is_string($version) && preg_match('/^[a-f0-9]{64}$/D', $version)) {
            $collector = WebsiteReport::collector();
            if ($collector !== '' && hash('sha256', $collector) !== $version) {
                $signature = hash_hmac('sha256', "collector\n".hash('sha256', $body)."\n".$collector, WebsiteReport::signingKey($machine));

                return response($collector, 200, [
                    'Content-Type' => 'application/octet-stream',
                    'X-Website-Release' => $signature,
                    'Cache-Control' => 'no-store',
                ]);
            }
        }

        return response()->noContent();
    }
}
