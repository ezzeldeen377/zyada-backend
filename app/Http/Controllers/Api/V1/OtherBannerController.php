<?php

namespace App\Http\Controllers\Api\V1;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\ModuleWiseBanner;
use App\Models\ModuleWiseWhyChoose;
use App\Support\ApiCache;
use Illuminate\Http\Request;

class OtherBannerController extends Controller
{
    public function get_banners(Request $request)
    {
        $module_id = $request->header('moduleId');
        $cacheSuffix = 'other_banners_' . (string) $module_id . '_' . app()->getLocale();

        $bannerData = ApiCache::remember('banners', $cacheSuffix, 900, function () use ($module_id) {
            $module = config('module.current_module_data') ?: Module::find($module_id);
            $banners = ModuleWiseBanner::Active()->where('module_id', $module_id)->where('type', 'promotional_banner')->get();

            $bannerData = null;

            if ($module && $module->module_type == 'parcel') {
                $bannerData['banners'] = $banners->toArray();
            } else {
                foreach ($banners as $banner) {
                    $key = $banner->key;
                    $value = $banner->value;
                    $bannerData[$key] = $value;
                    $bannerData[$key . '_full_url'] = Helpers::get_full_url('promotional_banner', $value, $banner?->storage[0]?->value ?? 'public');
                }
            }

            return $bannerData;
        }, ['modules']);

        return response()->json($bannerData, 200);
    }

    public function get_video_content(Request $request)
    {
        $module_id= $request->header('moduleId');

        $banners=ModuleWiseBanner::Active()->where('module_id', $module_id)->where('type','video_banner_content')->whereIn('key', ['section_title','banner_type','banner_video','banner_image','banner_video_content'])->get();

        $bannerData = [];

        foreach ($banners as $banner) {
            $key = $banner->key;
            $value = $banner->value;
            $bannerData[$key] = $value;
            if($key == 'banner_video_content'){
                $bannerData[$key.'_full_url'] = Helpers::get_full_url('promotional_banner/video',$value,$banner?->storage[0]?->value??'public');
            }elseif($key == 'banner_image'){
                $bannerData[$key.'_full_url'] = Helpers::get_full_url('promotional_banner',$value,$banner?->storage[0]?->value??'public');
            }
        }

        $banner_contents=ModuleWiseBanner::Active()->where('module_id', $module_id)->where('type','video_banner_content')->whereIn('key', ['content1_title','content1_subtitle','content2_title','content2_subtitle','content3_title','content3_subtitle'])->get();
//        $awsUrl = config('filesystems.disks.s3.url');
//        $awsBucket = config('filesystems.disks.s3.bucket');
//        $awsBaseURL = rtrim($awsUrl, '/').'/'.ltrim($awsBucket.'/');
        $data =  [
//            'banner_video_content_url' => asset('storage/app/public/promotional_banner/video'),
//            'promotional_banner_url' => asset('storage/app/public/promotional_banner'),
//            'banner_video_content_s3_url' => $awsBaseURL.'promotional_banner/video',
//            'promotional_banner_s3_url' => $awsBaseURL.'promotional_banner',
            'banner_contents' => $banner_contents
        ];
        $data = array_merge($data, $bannerData);
        return response()->json($data, 200);

    }

    public function get_why_choose(Request $request)
    {
        $module_id= $request->header('moduleId');

        $banners=ModuleWiseWhyChoose::Active()->where('module_id', $module_id)->get();
//        $awsUrl = config('filesystems.disks.s3.url');
//        $awsBucket = config('filesystems.disks.s3.bucket');
//        $awsBaseURL = rtrim($awsUrl, '/').'/'.ltrim($awsBucket.'/');
        $data =  [
//            'why_choose_url' => asset('storage/app/public/why_choose'),
//            'why_choose_s3_url' => $awsBaseURL.'why_choose',
            'banners' => $banners
        ];
        return response()->json($data, 200);

    }
}
