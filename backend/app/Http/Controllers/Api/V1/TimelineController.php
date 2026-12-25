<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomerTimeline;
use App\Models\Booking;
use App\Services\MediaService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;


class TimelineController extends Controller
{
    protected MediaService $mediaService;

    public function __construct(MediaService $mediaService)
    {
        $this->mediaService = $mediaService;
    }

    public function index(Request $request): JsonResponse
    {
        $customerId = $request->attributes->get('customer_id');
        $category = $request->query('category', 'all');
        $year = $request->query('year');
        $month = $request->query('month');
        
        $query = CustomerTimeline::query()->forCustomer($customerId);
        
        if ($category && $category !== 'all') {
            $query->byCategory($category);
        }
        
        if ($year && $month) {
            $query->byMonth($year, $month);
        }
        
        $entries = $query->chronological()->paginate(20);
        
        // Calculate stats
        $stats = [
            'total_visits' => CustomerTimeline::forCustomer($customerId)->count(),
            'total_spent' => CustomerTimeline::forCustomer($customerId)->sum('price') ?? 0,
            'avg_rating' => CustomerTimeline::forCustomer($customerId)->whereNotNull('rating')->avg('rating') ?? 0,
            'total_photos' => CustomerTimeline::forCustomer($customerId)
                ->where(fn($query)=>$query->whereNotNull('before_photo')->orWhereNotNull('after_photo'))
                ->count(),
        ];
        
        return response()->json([
            'entries' => $entries,
            'stats' => $stats,
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $customerId = $request->attributes->get('customer_id');
        
        $entry = CustomerTimeline::where('id', $id)
            ->where('customer_id', $customerId)
            ->firstOrFail();
        
        return response()->json([
            'entry' => $entry,
        ]);
    }

    public function uploadPhoto(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['photo'=>'required_without:media_id,unlink|prohibits:media_id,unlink|file|max:10240','media_id'=>'sometimes|uuid','unlink'=>'sometimes|accepted|required_with:expected','expected'=>'required_with:unlink|uuid','type'=>'required|in:before,after']);
        $customer = $request->user('portal')->customer_id;
        abort_unless($customer && $request->attributes->get('customer_id') === $customer,403);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($customer,$id,$request,$data) {
            $entry = CustomerTimeline::whereKey($id)->where('customer_id',$customer)->lockForUpdate()->firstOrFail();
            Booking::whereKey($entry->booking_id)->where('customer_id',$customer)
                ->where('provider_id',$entry->provider_id)->firstOrFail();
            $slot=$data['type'].'_photo';
            if (!empty($data['unlink'])) {
                abort_if($entry->{$slot}!==$data['expected'],409);
                $entry->{$slot}=null;
            } elseif (isset($data['media_id'])) {
                $access=app(\App\Services\MediaAuthorizationService::class);
                $entry->{$slot}=$access->within($access->scope($request->user('portal')),fn()=>
                    \App\Models\Media::where('customer_id',$customer)->where('purpose','timeline')
                        ->where('visibility','private')->whereKey($data['media_id'])->firstOrFail()->id);
            } else {
                $entry->{$slot}=$this->mediaService->upload($request->file('photo'),[
                    'directory'=>'timeline','attachable'=>$entry,'visibility'=>'private',
                ])->id;
            }
            $entry->saveOrFail();
            return response()->json(['entry'=>$entry],201);
        });
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'rating' => 'nullable|numeric|min:1|max:5',
            'notes' => 'nullable|string',
            'category' => 'nullable|string',
        ]);
        
        $customerId = $request->attributes->get('customer_id');
        
        $entry = CustomerTimeline::where('id', $id)
            ->where('customer_id', $customerId)
            ->firstOrFail();
        
        $entry->update($validated);
        
        return response()->json([
            'message' => 'Timeline entry updated',
            'entry' => $entry,
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $customerId = $request->attributes->get('customer_id');
        
        $entry = CustomerTimeline::where('id', $id)
            ->where('customer_id', $customerId)
            ->firstOrFail();
        
        // Removing a timeline entry does not authorize destruction of the original files.
        $entry->delete();
        
        return response()->json(['message' => 'Timeline entry deleted']);
    }
}
