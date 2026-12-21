<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Pagination\PageQuery;
use App\Models\DivingOffer;
use App\Services\OfferListCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class DivingOfferController extends Controller
{
    public function __construct(private readonly OfferListCache $offerListCache) {}

    public function index(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'q' => 'nullable|string|max:100',
            'region' => 'nullable|string|max:100',
            'tag' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => '驗證失敗',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $perPage = PageQuery::resolvePerPage($request->query('per_page'), 12);
        $page = PageQuery::resolvePage($request->query('page'));

        // key 只含正規化後的參數，無關參數與變形的分頁值才不會各自產生新快取
        $cacheKey = $this->offerListCache->key([
            'q' => $validated['q'] ?? null,
            'region' => $validated['region'] ?? null,
            'tag' => $validated['tag'] ?? null,
            'per_page' => $perPage,
            'page' => $page,
        ]);

        $result = Cache::remember($cacheKey, 180, function () use ($validated, $perPage, $page) {
            $query = DivingOffer::query()->visibleToPublic();

            if ($q = $validated['q'] ?? null) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('title', 'like', "%{$q}%")
                        ->orWhere('location', 'like', "%{$q}%")
                        ->orWhere('spot', 'like', "%{$q}%");
                });
            }

            if ($region = $validated['region'] ?? null) {
                $query->where('region', $region);
            }

            if ($tag = $validated['tag'] ?? null) {
                $query->where('tag', 'like', "%{$tag}%");
            }

            $paginated = $query->paginate($perPage, ['*'], 'page', $page);

            return [
                'items' => collect($paginated->items())->map(fn ($o) => $this->formatOffer($o, false))->values()->all(),
                'meta' => [
                    'total' => $paginated->total(),
                    'per_page' => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                ],
            ];
        });

        return response()->json([
            'status' => true,
            'data' => $result['items'],
            'meta' => $result['meta'],
        ]);
    }

    public function show(int $id)
    {
        $offer = DivingOffer::with('courseImages')->visibleToPublic()->find($id);

        if (! $offer) {
            return response()->json(['status' => false, 'message' => '課程不存在'], 404);
        }

        return response()->json(['status' => true, 'data' => $this->formatOffer($offer, true)]);
    }

    private function formatOffer(DivingOffer $offer, bool $withImages): array
    {
        $data = array_merge($offer->toArray(), [
            'cover_image_url' => $offer->cover_image_url,
        ]);

        if ($withImages) {
            $data['images'] = $offer->courseImages->map(fn ($img) => [
                'id' => $img->id,
                'url' => $img->url,
                'sort_order' => $img->sort_order,
            ])->values();
        }

        return $data;
    }
}
