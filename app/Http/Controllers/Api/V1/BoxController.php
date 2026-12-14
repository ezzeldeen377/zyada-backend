<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Box;
use App\Support\ApiCache;
use App\Models\Order;
use App\Models\Review;
use Illuminate\Http\Request;
use App\CentralLogics\Helpers;
use App\CentralLogics\ProductLogic;
use App\CentralLogics\StoreLogic;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class BoxController extends Controller
{
    /**
     * Get all available boxes.
     */
    public function index(Request $request, $store_id = null)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'nullable|integer|min:1|max:50',
            'offset' => 'nullable|integer|min:1',
            'store_id' => 'nullable|integer',
            'all_boxes' => 'nullable|in:true,false',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => Helpers::error_processor($validator)
            ], 403);
        }

        $limit = $request->input('limit', 10);
        $offset = $request->input('offset', 1);
        $store_id = $store_id ?? $request->store_id;
        $all_boxes = $request->query('all_boxes') == 'true';

        $zone_id = Helpers::format_zone_id($request->header('zoneId'));
        $coords = Helpers::getItemDistanceCoordinates($request);
        $category_id = $request->query('category_id');
        $moduleId = $request->header('moduleId');
        $cacheSuffix = 'index_' . implode('|', [
            (string) $moduleId, implode(',', $zone_id), (string) $category_id, (string) $store_id,
            $all_boxes ? '1' : '0', (string) $limit, (string) $offset,
            ApiCache::coordBucket($coords['latitude'] ?? null, $coords['longitude'] ?? null, 2),
            app()->getLocale(),
        ]);

        $data = ApiCache::remember('boxes', $cacheSuffix, 90, function () use ($moduleId, $zone_id, $category_id, $store_id, $all_boxes, $limit, $offset, $coords) {
            $boxes = Box::active()
                ->available()
                ->module($moduleId)
                ->when(!empty($zone_id), function ($query) use ($zone_id) {
                    return $query->whereHas('store', function ($q) use ($zone_id) {
                        $q->whereIn('zone_id', $zone_id);
                    });
                })
                ->when($category_id, function ($query) use ($category_id) {
                    return $query->where('category_id', $category_id);
                })
                ->when($store_id, function ($query) use ($store_id) {
                    return $query->where('store_id', $store_id);
                })
                ->when(!$store_id && !$all_boxes, function ($query) {
                    return $query->groupBy('store_id');
                })
                ->with(['store:id,name,logo,address,latitude,longitude', 'category:id,name'])
                ->latest()
                ->paginate($limit, ['*'], 'page', $offset);

            $boxes_data = collect($boxes->items())->map(function ($box) use ($coords) {
                if ($box->store && $coords) {
                    $box->distance = Helpers::calculate_distance(
                        $coords['latitude'], $coords['longitude'],
                        $box->store->latitude, $box->store->longitude
                    );
                } else {
                    $box->distance = null;
                }
                return $box;
            });

            return [
                'total_size' => $boxes->total(),
                'limit' => $limit,
                'offset' => $offset,
                'boxes' => $boxes_data->values()->toArray(),
            ];
        }, ['stores', 'modules']);

        return response()->json($data, 200);
    }

    /**
     * Get box details by ID — includes reviews and rating averages.
     */
    public function show(Request $request, $id)
    {
        $zone_id = Helpers::format_zone_id($request->header('zoneId'));

        $box = Box::active()
            ->available()
            ->module($request->header('moduleId'))
            ->when(!empty($zone_id), function ($query) use ($zone_id) {
                return $query->whereHas('store', function ($q) use ($zone_id) {
                    $q->whereIn('zone_id', $zone_id);
                });
            })
            ->withAvg('reviews', 'quality_rating')
            ->withAvg('reviews', 'value_rating')
            ->withAvg('reviews', 'packaging_rating')
            ->withAvg('reviews', 'service_rating')
            ->withAvg('reviews', 'usability_rating')
            ->withCount('reviews')
            ->with([
                'store:id,name,logo,address,latitude,longitude',
                'category:id,name',
                'reviews' => function ($query) {
                    $query->active()->with('customer:id,f_name,l_name,image')->latest()->limit(5);
                }
            ])
            ->find($id);

        if (!$box) {
            return response()->json([
                'errors' => [
                    ['code' => 'box', 'message' => translate('messages.box_not_found')]
                ]
            ], 404);
        }

        $coords = Helpers::getItemDistanceCoordinates($request);
        if ($box->store && $coords) {
            $box->distance = Helpers::calculate_distance(
                $coords['latitude'], $coords['longitude'],
                $box->store->latitude, $box->store->longitude
            );
        } else {
            $box->distance = null;
        }

        return response()->json($box, 200);
    }

    /**
     * Get paginated reviews for a box.
     */
    public function get_reviews(Request $request, $box_id)
    {
        $box = Box::find($box_id);
        if (!$box) {
            return response()->json([
                'errors' => [['code' => 'box', 'message' => translate('messages.box_not_found')]]
            ], 404);
        }

        $reviews = Review::with(['customer'])
            ->where('box_id', $box_id)
            ->active();

        if (isset($request['limit']) && $request['offset']) {
            $reviews = $reviews->paginate($request['limit'], ['*'], 'page', $request['offset']);
            $total = $reviews->total();
            $data = $reviews->items();
        } else {
            $reviews = $reviews->get();
            $total = $reviews->count();
            $data = $reviews;
        }

        // Add box name to each review
        $data->each(function ($item) use ($box) {
            $item->box_name = $box->name;
        });

        return response()->json([
            'total_size' => $total,
            'limit' => (int) $request['limit'],
            'offset' => (int) $request['offset'],
            'reviews' => $data,
        ], 200);
    }

    /**
     * Get overall rating for a box.
     */
    public function get_rating($box_id)
    {
        try {
            $box = Box::findOrFail($box_id);
            $overallRating = ProductLogic::get_overall_rating($box->reviews);
            return response()->json(floatval($overallRating[0]), 200);
        } catch (\Exception $e) {
            return response()->json(['errors' => $e->getMessage()], 403);
        }
    }

    /**
     * Submit a review for a box.
     */
    public function submit_review(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'box_id'           => 'required|integer',
                'order_id'         => 'required|integer',
                'quality_rating'   => 'required|numeric|min:1|max:5',
                'value_rating'     => 'required|numeric|min:1|max:5',
                'packaging_rating' => 'required|numeric|min:1|max:5',
                'service_rating'   => 'required|numeric|min:1|max:5',
                'usability_rating' => 'required|numeric|min:1|max:5',
            ]);

            $order = Order::find($request->order_id);
            if (!isset($order)) {
                $validator->errors()->add('order_id', translate('messages.order_data_not_found'));
            }

            $box = Box::find($request->box_id);
            if (!isset($box)) {
                $validator->errors()->add('box_id', translate('messages.box_not_found'));
            }

            if ($validator->errors()->count() > 0) {
                return response()->json(['errors' => Helpers::error_processor($validator)], 403);
            }

            // Check for duplicate review (same box + user + order)
            $existing = Review::where([
                'box_id'   => $request->box_id,
                'user_id'  => $request->user()->id,
                'order_id' => $request->order_id,
            ])->first();

            if (isset($existing)) {
                return response()->json([
                    'errors' => [
                        ['code' => 'review', 'message' => translate('messages.already_submitted')]
                    ]
                ], 403);
            }

            // Handle attachment uploads
            $image_array = [];
            if (!empty($request->file('attachment'))) {
                foreach ($request->file('attachment') as $image) {
                    if ($image != null) {
                        if (!Storage::disk('public')->exists('review')) {
                            Storage::disk('public')->makeDirectory('review');
                        }
                        array_push($image_array, Storage::disk('public')->put('review', $image));
                    }
                }
            }

            // Mark order as reviewed
            $order?->OrderReference?->update(['is_reviewed' => 1]);

            // Compute average rating
            $avg_rating = ($request->quality_rating + $request->value_rating + $request->packaging_rating + $request->service_rating + $request->usability_rating) / 5;

            $review = new Review;
            $review->user_id          = $request->user()->id;
            $review->box_id           = $request->box_id;
            $review->item_id          = null; // Explicitly null
            $review->order_id         = $request->order_id;
            $review->module_id        = $order->module_id;
            $review->store_id         = $box->store_id;
            $review->comment          = $request->comment ?? null;
            $review->rating           = round($avg_rating);
            $review->quality_rating   = $request->quality_rating;
            $review->value_rating     = $request->value_rating;
            $review->packaging_rating = $request->packaging_rating;
            $review->service_rating   = $request->service_rating;
            $review->usability_rating = $request->usability_rating;
            $review->attachment       = json_encode($image_array);
            $review->save();

            // Update store rating
            if ($box->store) {
                $store_rating = StoreLogic::update_store_rating($box->store->rating, (int) $review->rating);
                $box->store->rating = $store_rating;
                $box->store->save();
            }

            // Update box rating
            $box->rating = ProductLogic::update_rating($box->rating, (int) $review->rating);
            $box->avg_rating = ProductLogic::get_avg_rating(json_decode($box->rating, true));
            $box->save();
            $box->increment('rating_count');

            return response()->json(['message' => translate('messages.review_submited_successfully')], 200);
        } catch (\Exception $e) {
            return response()->json([
                'errors' => [
                    ['code' => 'error', 'message' => $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()]
                ]
            ], 500);
        }
    }

    /**
     * Get top deals today — boxes ending soon or with low stock.
     */
    public function top_deals_today(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'nullable|integer|min:1|max:50',
            'offset' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => Helpers::error_processor($validator)
            ], 403);
        }

        $limit = $request->input('limit', 10);
        $offset = $request->input('offset', 1);

        $zone_id = Helpers::format_zone_id($request->header('zoneId'));
        $coords = Helpers::getItemDistanceCoordinates($request);
        $moduleId = $request->header('moduleId');
        $cacheSuffix = 'top_deals_' . implode('|', [
            (string) $moduleId, implode(',', $zone_id), (string) $limit, (string) $offset,
            ApiCache::coordBucket($coords['latitude'] ?? null, $coords['longitude'] ?? null, 2),
            app()->getLocale(),
        ]);

        $data = ApiCache::remember('boxes', $cacheSuffix, 90, function () use ($moduleId, $zone_id, $limit, $offset, $coords) {
            $low_stock_threshold = 5;

            $boxes = Box::active()
                ->available()
                ->module($moduleId)
                ->when(!empty($zone_id), function ($query) use ($zone_id) {
                    return $query->whereHas('store', function ($q) use ($zone_id) {
                        $q->whereIn('zone_id', $zone_id);
                    });
                })
                ->where(function ($query) use ($low_stock_threshold) {
                    $query->whereBetween('end_date', [now(), now()->addDays(3)])
                        ->orWhere('available_count', '<=', $low_stock_threshold);
                })
                ->with(['store:id,name,logo,address,latitude,longitude', 'category:id,name'])
                ->orderBy('end_date', 'asc')
                ->orderBy('available_count', 'asc')
                ->paginate($limit, ['*'], 'page', $offset);

            $boxes_data = collect($boxes->items())->map(function ($box) use ($coords) {
                if ($box->store && $coords) {
                    $box->distance = Helpers::calculate_distance(
                        $coords['latitude'], $coords['longitude'],
                        $box->store->latitude, $box->store->longitude
                    );
                } else {
                    $box->distance = null;
                }

                $ending_soon = $box->end_date && $box->end_date->isPast() == false && $box->end_date->lte(now()->addDays(3));
                $low_stock = $box->available_count <= 5;

                if ($ending_soon && $low_stock) {
                    $box->deal_type = 'both';
                } elseif ($ending_soon) {
                    $box->deal_type = 'ending_soon';
                } else {
                    $box->deal_type = 'low_stock';
                }

                return $box;
            });

            return [
                'total_size' => $boxes->total(),
                'limit' => $limit,
                'offset' => $offset,
                'boxes' => $boxes_data->values()->toArray(),
            ];
        }, ['stores', 'modules']);

        return response()->json($data, 200);
    }
}
