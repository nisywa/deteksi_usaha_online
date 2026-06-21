<?php

namespace App\Http\Controllers;

use App\Models\Business;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class GisController extends Controller
{
    private const NEARBY_SEARCH_TERMS = [
        'usaha',
        'toko',
        'warung',
        'restoran',
        'cafe',
        'minimarket',
        'supermarket',
        'apotek',
        'klinik',
        'salon',
        'laundry',
        'bengkel',
        'hotel',
        'jasa',
    ];

    private const MAX_NEARBY_RESULTS = 500;

    private const DETAIL_LOOKUP_LIMIT = 60;

    private const CITY_CENTER_OVERRIDES = [
        'pinrang' => [
            'lat' => -3.7857,
            'lng' => 119.6522,
            'display_name' => 'Pusat Kota Pinrang, Watang Sawitto, Kabupaten Pinrang, Sulawesi Selatan, Indonesia',
        ],
    ];

    public function index(): View
    {
        return view('dashboard');
    }

    public function geocode(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'q' => ['required', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return Response::json(['error' => 'Parameter pencarian wajib diisi.'], 400);
        }

        $query = $validator->validated()['q'];

        $key = config('services.google_maps.key');
        if (empty($key)) {
            return Response::json(['error' => 'Google Maps API key belum dikonfigurasi.'], 500);
        }

        try {
            $items = $this->geocodeLocation($query, $key);
        } catch (\Exception $e) {
            return Response::json(['error' => 'Gagal mengambil data geocoding dari Google Maps API.', 'detail' => $e->getMessage()], 500);
        }

        $results = array_map(function ($item) {
            $latitude = $item['geometry']['location']['lat'] ?? null;
            $longitude = $item['geometry']['location']['lng'] ?? null;
            $displayName = $item['formatted_address'] ?? null;

            return [
                'place_id' => $item['place_id'] ?? null,
                'name' => $displayName,
                'address' => $displayName,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'types' => $item['types'] ?? [],
                'location_type' => $item['geometry']['location_type'] ?? null,
                'viewport' => $item['geometry']['viewport'] ?? null,
                // compatibility with existing frontend which expects 'lat','lon','display_name'
                'lat' => $latitude,
                'lon' => $longitude,
                'display_name' => $displayName,
            ];
        }, $items);

        return Response::json($results);
    }

    public function nearby(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'lat' => ['required', 'numeric'],
            'lon' => ['required', 'numeric'],
            'radius' => ['nullable', 'integer', 'min:100', 'max:50000'],
            'max_results' => ['nullable', 'integer', 'min:20', 'max:300'],
        ]);

        if ($validator->fails()) {
            return Response::json(['error' => 'Koordinat tidak valid.'], 400);
        }

        $validated = $validator->validated();
        $lat = $validated['lat'];
        $lon = $validated['lon'];
        $radius = $validated['radius'] ?? 1500;
        $maxResults = $validated['max_results'] ?? self::MAX_NEARBY_RESULTS;
        $candidateLimit = min($maxResults * 2, 300);

        $key = config('services.google_maps.key');
        if (empty($key)) {
            return Response::json(['error' => 'Google Maps API key belum dikonfigurasi.'], 500);
        }

        try {
            $places = $this->collectNearbyPlacesFast($key, $lat, $lon, $radius, $candidateLimit);
        } catch (\Exception $e) {
            return Response::json(['error' => 'Gagal mengambil data dari Google Places API.', 'detail' => $e->getMessage()], 500);
        }

        usort($places, function ($a, $b) {
            return ($a['_distance_meters'] ?? PHP_INT_MAX) <=> ($b['_distance_meters'] ?? PHP_INT_MAX);
        });

        $places = array_slice($places, 0, $maxResults);
        $detailsByPlaceId = $this->fetchPlaceDetails(array_slice($places, 0, self::DETAIL_LOOKUP_LIMIT), $key);
        $results = [];

        foreach ($places as $place) {
            $placeId = $place['place_id'] ?? null;
            $details = $detailsByPlaceId[$placeId] ?? [];

            $name = $details['name'] ?? $place['name'] ?? 'Usaha Tanpa Nama';
            $address = $details['formatted_address'] ?? $place['vicinity'] ?? null;
            $latitude = $details['geometry']['location']['lat'] ?? ($place['geometry']['location']['lat'] ?? null);
            $longitude = $details['geometry']['location']['lng'] ?? ($place['geometry']['location']['lng'] ?? null);

            if ($latitude === null || $longitude === null) {
                continue;
            }

            $distanceMeters = $place['_distance_meters']
                ?? $this->distanceMeters((float) $lat, (float) $lon, (float) $latitude, (float) $longitude);
            if ($distanceMeters > $radius) {
                continue;
            }

            $website = $details['website'] ?? null;
            $phone = $details['formatted_phone_number'] ?? ($place['phone'] ?? null);

            $facebook = null;
            $instagram = null;
            $shopee = null;
            $tokopedia = null;
            $tiktok = null;
            if (!empty($website)) {
                if (stripos($website, 'facebook.com') !== false) {
                    $facebook = $website;
                }
                if (stripos($website, 'instagram.com') !== false) {
                    $instagram = $website;
                }
                if (stripos($website, 'shopee.') !== false) {
                    $shopee = $website;
                }
                if (stripos($website, 'tokopedia.com') !== false) {
                    $tokopedia = $website;
                }
                if (stripos($website, 'tiktok.com') !== false) {
                    $tiktok = $website;
                }
            }

            $opening_hours = null;
            if (!empty($details['opening_hours'])) {
                if (!empty($details['opening_hours']['weekday_text']) && is_array($details['opening_hours']['weekday_text'])) {
                    $opening_hours = implode('; ', $details['opening_hours']['weekday_text']);
                } elseif (isset($details['opening_hours']['open_now'])) {
                    $opening_hours = $details['opening_hours']['open_now'] ? 'open' : 'closed';
                }
            }

            $score = Business::computeDigitalScore([
                'website' => $website,
                'facebook' => $facebook,
                'instagram' => $instagram,
                'whatsapp' => null,
                'shopee' => $shopee,
                'tokopedia' => $tokopedia,
                'tiktok' => $tiktok,
                'phone' => $phone,
                'email' => null,
                'opening_hours' => $opening_hours,
                'ecommerce' => $shopee ?: $tokopedia,
                'name' => $name,
            ]);

            $results[] = [
                'id' => $placeId,
                'type' => 'google_place',
                'place_id' => $placeId,
                'name' => $name,
                'address' => $address,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'website' => $website,
                'facebook' => $facebook,
                'instagram' => $instagram,
                'whatsapp' => null,
                'shopee' => $shopee,
                'tokopedia' => $tokopedia,
                'tiktok' => $tiktok,
                'phone' => $phone,
                'email' => null,
                'rating' => $details['rating'] ?? ($place['rating'] ?? null),
                'total_reviews' => $details['user_ratings_total'] ?? ($place['user_ratings_total'] ?? null),
                'google_maps_url' => $details['url'] ?? null,
                'distance_meters' => (int) round($distanceMeters),
                'tags' => $details,
                'digital_score' => $score,
                'digital_level' => Business::buildDigitalLevel($score),
            ];
        }

        usort($results, function ($a, $b) {
            return [$a['distance_meters'], -$a['digital_score'], -($a['total_reviews'] ?? 0)]
                <=> [$b['distance_meters'], -$b['digital_score'], -($b['total_reviews'] ?? 0)];
        });

        $results = array_slice($results, 0, $maxResults);

        return Response::json($results);
    }

    public function list()
    {
        $businesses = Business::orderBy('digital_score', 'desc')->get();
        return Response::json($businesses);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1024'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'website' => ['nullable', 'string', 'max:255'],
            'instagram' => ['nullable', 'string', 'max:255'],
            'facebook' => ['nullable', 'string', 'max:255'],
            'whatsapp' => ['nullable', 'string', 'max:255'],
            'shopee' => ['nullable', 'string', 'max:255'],
            'tokopedia' => ['nullable', 'string', 'max:255'],
            'tiktok' => ['nullable', 'string', 'max:255'],
        ]);

        $score = Business::computeDigitalScore($validated);
        $validated['digital_score'] = $score;
        $validated['digital_level'] = Business::buildDigitalLevel($score);

        $business = Business::create($validated);

        return Response::json($business, 201);
    }

    public function stats()
    {
        $stats = Business::query()
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('AVG(digital_score) as average_score')
            ->first();

        $levels = Business::query()
            ->selectRaw('digital_level, COUNT(*) as count')
            ->groupBy('digital_level')
            ->get();

        $onlineCount = Business::query()
            ->whereNotNull('website')
            ->orWhereNotNull('instagram')
            ->orWhereNotNull('facebook')
            ->count();

        return Response::json([
            'total' => (int) $stats->total,
            'average_score' => round($stats->average_score ?? 0, 1),
            'online_presence' => $onlineCount,
            'levels' => $levels,
        ]);
    }

    private function firstTag(array $tags, array $keys)
    {
        foreach ($keys as $key) {
            if (!empty($tags[$key])) {
                return $tags[$key];
            }
        }

        return null;
    }

    private function geocodeLocation(string $query, string $key): array
    {
        $override = $this->cityCenterOverride($query);
        if ($override) {
            return [$override];
        }

        foreach ($this->geocodeQueries($query) as $geocodeQuery) {
            $response = Http::withHeaders([
                'User-Agent' => 'UsahaOnlineDetector/1.0 (+https://example.com)',
            ])->timeout(20)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                'address' => $geocodeQuery,
                'key' => $key,
                'region' => 'id',
                'language' => 'id',
            ]);

            if ($response->failed()) {
                throw new \RuntimeException('Status HTTP ' . $response->status());
            }

            $status = $response->json('status');
            if ($status === 'ZERO_RESULTS') {
                continue;
            }

            if ($status !== 'OK') {
                throw new \RuntimeException($response->json('error_message') ?? 'Status Google Maps tidak valid: ' . $status);
            }

            $items = $response->json('results', []);
            if (!empty($items)) {
                return $items;
            }
        }

        return [];
    }

    private function geocodeQueries(string $query): array
    {
        $queries = [];

        if ($this->looksLikeAreaQuery($query)) {
            $queries[] = 'pusat kota ' . $query . ', Indonesia';
        }

        $queries[] = $query . ', Indonesia';
        $queries[] = $query;

        return array_values(array_unique($queries));
    }

    private function cityCenterOverride(string $query): ?array
    {
        $normalized = $this->normalizeLocationQuery($query);

        foreach (self::CITY_CENTER_OVERRIDES as $city => $center) {
            if ($normalized === $city || $normalized === 'kota ' . $city || $normalized === 'pusat kota ' . $city) {
                return [
                    'place_id' => 'manual_city_center_' . $city,
                    'formatted_address' => $center['display_name'],
                    'geometry' => [
                        'location' => [
                            'lat' => $center['lat'],
                            'lng' => $center['lng'],
                        ],
                        'location_type' => 'APPROXIMATE',
                    ],
                    'types' => ['locality', 'political'],
                ];
            }
        }

        return null;
    }

    private function normalizeLocationQuery(string $query): string
    {
        $normalized = strtolower(trim($query));
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
        $normalized = str_replace(['kabupaten ', 'kab. ', 'kec. ', 'kecamatan '], '', $normalized);
        $normalized = str_replace([', indonesia', ', sulawesi selatan', ', sulsel'], '', $normalized);
        $normalized = preg_replace('/\s+(indonesia|sulawesi selatan|sulsel)$/', '', $normalized) ?? $normalized;

        return trim($normalized);
    }

    private function looksLikeAreaQuery(string $query): bool
    {
        $normalized = strtolower($query);

        if (preg_match('/\d/', $normalized)) {
            return false;
        }

        foreach (['jalan ', 'jl ', 'jl. ', 'lorong ', 'gang ', 'komplek ', 'perumahan '] as $addressHint) {
            if (str_contains($normalized, $addressHint)) {
                return false;
            }
        }

        return true;
    }

    private function collectNearbyPlacesFast(
        string $key,
        float|string $lat,
        float|string $lon,
        int $radius,
        int $maxResults
    ): array {
        $responses = Http::pool(function (Pool $pool) use ($key, $lat, $lon, $radius) {
            return array_map(function ($keyword) use ($pool, $key, $lat, $lon, $radius) {
                return $pool->withHeaders([
                    'User-Agent' => 'UsahaOnlineDetector/1.0 (+https://example.com)',
                ])->timeout(18)->get('https://maps.googleapis.com/maps/api/place/nearbysearch/json', [
                    'location' => $lat . ',' . $lon,
                    'radius' => $radius,
                    'keyword' => $keyword,
                    'language' => 'id',
                    'key' => $key,
                ]);
            }, self::NEARBY_SEARCH_TERMS);
        });

        $places = [];
        $seenPlaceIds = [];
        $lastError = null;

        foreach ($responses as $response) {
            if (!$response || $response->failed()) {
                $lastError = $response ? 'Status HTTP ' . $response->status() : 'Respons kosong dari Google Places';
                continue;
            }

            $status = $response->json('status');
            if ($status === 'ZERO_RESULTS') {
                continue;
            }

            if ($status !== 'OK') {
                $lastError = $response->json('error_message') ?? 'Status Google Places tidak valid: ' . $status;
                continue;
            }

            foreach ($response->json('results', []) as $place) {
                if ($this->appendPlaceWithinRadius($places, $seenPlaceIds, $place, $lat, $lon, $radius)) {
                    if (count($places) >= $maxResults) {
                        break 2;
                    }
                }
            }
        }

        if (empty($places) && $lastError) {
            throw new \RuntimeException($lastError);
        }

        return $places;
    }

    private function appendPlaceWithinRadius(
        array &$places,
        array &$seenPlaceIds,
        array $place,
        float|string $lat,
        float|string $lon,
        int $radius
    ): bool {
        $placeId = $place['place_id'] ?? null;
        if (!$placeId || isset($seenPlaceIds[$placeId])) {
            return false;
        }

        $placeLat = $place['geometry']['location']['lat'] ?? null;
        $placeLon = $place['geometry']['location']['lng'] ?? null;
        if ($placeLat === null || $placeLon === null) {
            return false;
        }

        $distanceMeters = $this->distanceMeters((float) $lat, (float) $lon, (float) $placeLat, (float) $placeLon);
        if ($distanceMeters > $radius) {
            return false;
        }

        $seenPlaceIds[$placeId] = true;
        $place['_distance_meters'] = $distanceMeters;
        $places[] = $place;

        return true;
    }

    private function collectNearbyPlaces(
        array &$places,
        array &$seenPlaceIds,
        string $key,
        float|string $lat,
        float|string $lon,
        int $radius,
        int $maxResults,
        array $searchParams
    ): void {
        $pageToken = null;
        $page = 0;
        $tokenRetries = 0;

        do {
            if ($pageToken) {
                sleep(2);
            }

            $params = array_merge([
                'location' => $lat . ',' . $lon,
                'radius' => $radius,
                'language' => 'id',
                'key' => $key,
            ], $searchParams);

            if ($pageToken) {
                $params = [
                    'pagetoken' => $pageToken,
                    'language' => 'id',
                    'key' => $key,
                ];
            }

            $response = Http::withHeaders([
                'User-Agent' => 'UsahaOnlineDetector/1.0 (+https://example.com)',
            ])->timeout(40)->get('https://maps.googleapis.com/maps/api/place/nearbysearch/json', $params);

            if ($response->failed()) {
                $status = $response->status();
                $body = (string) $response->body();
                $excerpt = strlen($body) > 512 ? substr($body, 0, 512) . '...' : $body;

                throw new \RuntimeException("HTTP {$status}: {$excerpt}");
            }

            $status = $response->json('status');

            if ($status === 'INVALID_REQUEST' && $pageToken) {
                $tokenRetries++;
                if ($tokenRetries > 2) {
                    break;
                }

                sleep(1);
                continue;
            }

            $tokenRetries = 0;

            if ($status === 'ZERO_RESULTS') {
                break;
            }

            if ($status !== 'OK') {
                $message = $response->json('error_message') ?? 'Status Google Places tidak valid: ' . $status;
                throw new \RuntimeException($message);
            }

            foreach ($response->json('results', []) as $place) {
                $placeId = $place['place_id'] ?? null;
                if (!$placeId || isset($seenPlaceIds[$placeId])) {
                    continue;
                }

                $placeLat = $place['geometry']['location']['lat'] ?? null;
                $placeLon = $place['geometry']['location']['lng'] ?? null;
                if ($placeLat === null || $placeLon === null) {
                    continue;
                }

                if ($this->distanceMeters((float) $lat, (float) $lon, (float) $placeLat, (float) $placeLon) > $radius) {
                    continue;
                }

                $seenPlaceIds[$placeId] = true;
                $places[] = $place;

                if (count($places) >= $maxResults) {
                    break 2;
                }
            }

            $pageToken = $response->json('next_page_token');
            $page++;
        } while ($pageToken && $page < 3);
    }

    private function fetchPlaceDetails(array $places, string $key): array
    {
        $details = [];

        foreach (array_chunk($places, 20) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk, $key) {
                return array_map(function ($place) use ($pool, $key) {
                    return $pool->withHeaders([
                        'User-Agent' => 'UsahaOnlineDetector/1.0 (+https://example.com)',
                    ])->timeout(12)->get('https://maps.googleapis.com/maps/api/place/details/json', [
                        'place_id' => $place['place_id'],
                        'fields' => 'name,formatted_address,geometry,website,formatted_phone_number,opening_hours,types,adr_address,url,rating,user_ratings_total',
                        'language' => 'id',
                        'key' => $key,
                    ]);
                }, $chunk);
            });

            foreach ($chunk as $index => $place) {
                $placeId = $place['place_id'] ?? null;
                $response = $responses[$index] ?? null;

                if (!$placeId || !$response || $response->failed()) {
                    continue;
                }

                $details[$placeId] = $response->json('result', []);
            }
        }

        return $details;
    }

    private function distanceMeters(float $fromLat, float $fromLon, float $toLat, float $toLon): float
    {
        $earthRadius = 6371000;
        $latDelta = deg2rad($toLat - $fromLat);
        $lonDelta = deg2rad($toLon - $fromLon);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($fromLat)) * cos(deg2rad($toLat)) * sin($lonDelta / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
