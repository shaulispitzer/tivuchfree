<?php

namespace App\Http\Controllers;

use App\Data\Forms\PropertyFormData;
use App\Data\PropertyData;
use App\Data\PropertyFormOptionsData;
use App\Enums\PropertyAccess;
use App\Enums\PropertyAirConditioning;
use App\Enums\PropertyApartmentCondition;
use App\Enums\PropertyFurnished;
use App\Enums\PropertyKitchenDiningRoom;
use App\Enums\PropertyLeaseType;
use App\Enums\PropertyPorchGarden;
use App\Http\Requests\MarkPropertyAsTakenRequest;
use App\Jobs\GeocodeProperty;
use App\Jobs\ProcessNewPropertyListing;
use App\Jobs\TranslatePropertyAdditionalInfo;
use App\Mail\PropertyListingStatusChange;
use App\Mail\PropertyReportedTaken;
use App\Mail\PropertyReportedTivuchFee;
use App\Models\Advertisement;
use App\Models\Neighbourhood;
use App\Models\Property;
use App\Models\Street;
use App\Models\TempUpload;
use App\Services\MapViewRecorder;
use App\Services\PropertyStatRecorder;
use App\Support\PropertyListAds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class PropertyController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, MapViewRecorder $mapViewRecorder)
    {
        $query = $request->query();
        if (isset($query['neighbourhood']) && ! isset($query['neighbourhoods'])) {
            $query['neighbourhoods'] = [$query['neighbourhood']];
        }
        $validated = Validator::make($query, [
            'neighbourhoods' => ['nullable', 'array'],
            'neighbourhoods.*' => ['required', 'integer', Rule::exists('neighbourhoods', 'id')],
            'availability' => ['nullable', Rule::in(['all', 'available'])],
            'bedrooms_min' => ['nullable', 'numeric', 'min:0'],
            'bedrooms_max' => ['nullable', 'numeric', 'min:0'],
            'furnished' => ['nullable', Rule::enum(PropertyFurnished::class)],
            'type' => ['nullable', Rule::enum(PropertyLeaseType::class)],
            'available_from' => ['nullable', 'date'],
            'available_to' => ['nullable', 'date', 'after_or_equal:available_from'],
            'sort' => ['nullable', Rule::in(['price_asc', 'price_desc', 'newest', 'oldest'])],
            'view' => ['nullable', Rule::in(['list', 'map'])],
        ])->validate();

        $bedroomsMin = isset($validated['bedrooms_min']) ? (float) $validated['bedrooms_min'] : null;
        $bedroomsMax = isset($validated['bedrooms_max']) ? (float) $validated['bedrooms_max'] : null;
        $availability = $validated['availability'] ?? 'all';
        $type = $validated['type'] ?? null;
        $sort = $validated['sort'] ?? 'newest';
        $view = $validated['view'] ?? 'list';

        $neighbourhoods = isset($validated['neighbourhoods']) && is_array($validated['neighbourhoods'])
            ? array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $validated['neighbourhoods'])))
            : [];

        $propertiesQuery = Property::query()
            ->with(['media'])
            ->when($neighbourhoods !== [], function ($query) use ($neighbourhoods) {
                $query->where(function ($q) use ($neighbourhoods) {
                    foreach ($neighbourhoods as $n) {
                        $q->orWhereJsonContains('neighbourhoods', $n);
                    }
                });
            })
            ->when($availability === 'available', function ($query) {
                $query->where('taken', false);
            })
            ->when(isset($validated['furnished']), function ($query) use ($validated) {
                $query->where('furnished', $validated['furnished']);
            })
            ->when($type !== null, function ($query) use ($type) {
                $query->where('type', $type);
            })
            ->when(
                $bedroomsMin !== null || $bedroomsMax !== null,
                function ($query) use ($bedroomsMin, $bedroomsMax) {
                    if ($bedroomsMin !== null && $bedroomsMax !== null) {
                        $query->whereBetween('bedrooms', [
                            min($bedroomsMin, $bedroomsMax),
                            max($bedroomsMin, $bedroomsMax),
                        ]);

                        return;
                    }

                    $query->where('bedrooms', $bedroomsMin ?? $bedroomsMax);
                },
            )
            ->when($type === PropertyLeaseType::MediumTerm->value, function ($query) use ($validated) {
                if (isset($validated['available_from'])) {
                    $query->whereDate('available_from', '<=', $validated['available_from']);
                }

                if (isset($validated['available_to'])) {
                    $query->whereDate('available_to', '>=', $validated['available_to']);
                }
            });

        $propertiesQuery = match ($sort) {
            'price_asc' => $propertiesQuery->orderBy('price')->orderByDesc('created_at'),
            'price_desc' => $propertiesQuery->orderByDesc('price')->orderByDesc('created_at'),
            'oldest' => $propertiesQuery->oldest(),
            default => $propertiesQuery->latest(),
        };

        if ($view === 'map') {
            $mapViewRecorder->record($request);

            $properties = $propertiesQuery
                ->get()
                ->map(fn (Property $property) => (
                    PropertyData::fromModel($property)->only('id', 'price', 'bedrooms', 'lat', 'lon', 'type', 'taken')->toArray()
                ))
                ->values()
                ->all();

            return Inertia::render('properties/Map', [
                'properties' => $properties,
                'can_create' => Auth::check(),
                'subscription_otp_pending' => session('subscription_otp_pending'),
                'filters' => [
                    'neighbourhoods' => $neighbourhoods,
                    'availability' => $availability,
                    'bedrooms_min' => $bedroomsMin,
                    'bedrooms_max' => $bedroomsMax,
                    'furnished' => $validated['furnished'] ?? null,
                    'type' => $type,
                    'available_from' => $validated['available_from'] ?? null,
                    'available_to' => $validated['available_to'] ?? null,
                    'sort' => $sort,
                    'view' => $view,
                ],
                'neighbourhood_options' => Neighbourhood::optionData(),
                'furnished_options' => array_map(
                    fn (PropertyFurnished $furnished) => [
                        'value' => $furnished->value,
                        'label' => $furnished->label(),
                    ],
                    PropertyFurnished::cases(),
                ),
                'type_options' => array_map(
                    fn (PropertyLeaseType $leaseType) => [
                        'value' => $leaseType->value,
                        'label' => $leaseType->label(),
                    ],
                    PropertyLeaseType::cases(),
                ),
            ]);
        }

        $properties = $propertiesQuery
            ->paginate(24)
            ->withQueryString()
            ->through(fn (Property $property) => (
                PropertyData::fromModel($property)->only('id', 'price', 'neighbourhoods', 'neighbourhood_labels', 'street', 'lat', 'lon', 'building_number', 'floor', 'type', 'available_from', 'available_to', 'bedrooms', 'square_meter', 'views', 'furnished', 'taken', 'tivuch_fee', 'image_thumb_urls', 'main_image_thumb_url', 'created_at')->toArray()
            ));

        return Inertia::render('properties/List', [
            'properties' => $properties,
            'ads' => Advertisement::activeForList(),
            'ad_offset' => PropertyListAds::countBefore($properties->firstItem() ?? 1),
            'ad_insert_after' => PropertyListAds::insertAfterIndexes(
                $properties->count(),
                $properties->firstItem() ?? 1,
            ),
            'can_create' => Auth::check(),
            'subscription_otp_pending' => session('subscription_otp_pending'),
            'filters' => [
                'neighbourhoods' => $neighbourhoods,
                'availability' => $availability,
                'bedrooms_min' => $bedroomsMin,
                'bedrooms_max' => $bedroomsMax,
                'furnished' => $validated['furnished'] ?? null,
                'type' => $type,
                'available_from' => $validated['available_from'] ?? null,
                'available_to' => $validated['available_to'] ?? null,
                'sort' => $sort,
                'view' => $view,
            ],
            'neighbourhood_options' => Neighbourhood::optionData(),
            'furnished_options' => array_map(
                fn (PropertyFurnished $furnished) => [
                    'value' => $furnished->value,
                    'label' => $furnished->label(),
                ],
                PropertyFurnished::cases(),
            ),
            'type_options' => array_map(
                fn (PropertyLeaseType $leaseType) => [
                    'value' => $leaseType->value,
                    'label' => $leaseType->label(),
                ],
                PropertyLeaseType::cases(),
            ),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $this->authorize('create', Property::class);

        return Inertia::render('properties/Create', [
            'options' => $this->formOptions(),
            'hasExistingListings' => $request->user()->properties()->exists(),
        ]);
    }

    public function streets(Request $request): JsonResponse
    {
        $this->authorize('create', Property::class);

        $validated = Validator::make($request->query(), [
            'neighbourhoods' => ['nullable', 'array', 'min:1', 'max:3'],
            'neighbourhoods.*' => ['required', 'integer', Rule::exists('neighbourhoods', 'id'), 'distinct'],
        ])->validate();

        return response()->json([
            'streets' => $this->streetOptions($validated['neighbourhoods'] ?? []),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PropertyFormData $data, Request $request)
    {
        Validator::make($request->all(), [
            'confirm_no_tivuch_fee' => ['required', 'accepted'],
        ])->validate();

        Validator::make([
            'neighbourhoods' => $data->neighbourhoods,
            'street' => $data->street,
            'floor' => $data->floor,
            'price' => $data->price,
            'square_meter' => $data->square_meter,
            'bathrooms' => $data->bathrooms,
        ], [
            'neighbourhoods' => ['required', 'array', 'min:1', 'max:3'],
            'neighbourhoods.*' => ['required', 'integer', Rule::exists('neighbourhoods', 'id'), 'distinct'],
            'street' => ['required', 'integer', 'exists:streets,id'],
            'floor' => ['required', 'numeric', 'decimal:0,1'],
            'price' => ['required', 'numeric', 'min:0'],
            'square_meter' => ['required', 'numeric', 'min:0'],
            'bathrooms' => ['required', 'numeric', 'min:0'],
        ])->validate();

        $streetInHebrew = Street::query()
            ->find($data->street)
            ?->getTranslation('name', 'he');

        if (! is_string($streetInHebrew) || $streetInHebrew === '') {
            throw ValidationException::withMessages([
                'street' => 'Please select a valid street.',
            ]);
        }

        if ($data->type === PropertyLeaseType::LongTerm) {
            $data->available_to = null;
        }
        $property = DB::transaction(function () use ($data, $request, $streetInHebrew) {
            $additionalInfo = $this->resolveAdditionalInfoForImmediateSave(
                $data->additional_info,
                $data->additional_info_en,
                $data->additional_info_he,
            );

            $property = Property::create([
                'user_id' => $request->user()->id,
                'contact_name' => $data->contact_name,
                'contact_phone' => $data->contact_phone,
                'contact_phone_2' => $data->contact_phone_2,
                'neighbourhoods' => array_values(array_unique(array_map(static fn (int $id): int => $id, $data->neighbourhoods))),
                'price' => $data->price,
                'building_number' => $data->building_number,
                'street' => $streetInHebrew,
                'lat' => null,
                'lon' => null,
                'floor' => $data->floor,
                'type' => $data->type,
                'available_from' => $data->available_from,
                'available_to' => $data->available_to,
                'bedrooms' => $data->bedrooms,
                'square_meter' => $data->square_meter,
                'furnished' => $data->furnished,
                'bathrooms' => $data->bathrooms,
                'access' => $data->access,
                'kitchen_dining_room' => $data->kitchen_dining_room,
                'porch_garden' => $data->porch_garden,
                'succah_porch' => $data->succah_porch,
                'air_conditioning' => $data->air_conditioning,
                'apartment_condition' => $data->apartment_condition,
                'additional_info' => $additionalInfo === [] ? null : $additionalInfo,
                'has_dud_shemesh' => $data->has_dud_shemesh,
                'has_machsan' => $data->has_machsan,
                'has_parking_spot' => $data->has_parking_spot,
            ]);

            $mediaIds = $data->image_media_ids ? array_values(array_unique($data->image_media_ids)) : [];

            if (! $data->temp_upload_id || $mediaIds === []) {
                return $property;
            }

            if (count($mediaIds) > 6) {
                throw ValidationException::withMessages([
                    'image_media_ids' => 'You can upload up to 6 images.',
                ]);
            }

            $tempUpload = TempUpload::query()
                ->whereKey($data->temp_upload_id)
                ->where('user_id', $request->user()->id)
                ->first();

            if (! $tempUpload) {
                throw ValidationException::withMessages([
                    'temp_upload_id' => 'Invalid upload session.',
                ]);
            }

            $mediaItems = $tempUpload->media()
                ->where('collection_name', 'images')
                ->whereIn('id', $mediaIds)
                ->get()
                ->keyBy('id');

            if ($mediaItems->count() !== count($mediaIds)) {
                throw ValidationException::withMessages([
                    'image_media_ids' => 'One or more images are missing.',
                ]);
            }

            $mainId = $data->main_image_media_id ?? $mediaIds[0];

            if (! in_array($mainId, $mediaIds, true)) {
                throw ValidationException::withMessages([
                    'main_image_media_id' => 'Main image must be one of the uploaded images.',
                ]);
            }

            $mainMedia = $mediaItems->get($mainId);

            if (! $mainMedia) {
                throw ValidationException::withMessages([
                    'main_image_media_id' => 'Main image is missing.',
                ]);
            }

            $mainMedia->move($property, 'main_image');

            $order = 1;
            foreach ($mediaIds as $mediaId) {
                if ((int) $mediaId === (int) $mainId) {
                    continue;
                }

                $media = $mediaItems->get($mediaId);

                if (! $media) {
                    continue;
                }

                $moved = $media->move($property, 'images');

                $moved->update([
                    'order_column' => $order,
                ]);

                $order++;
            }

            TempUpload::destroy($tempUpload->getKey());

            return $property;
        });

        $normalizedAdditionalInfo = is_string($data->additional_info) ? trim($data->additional_info) : '';

        ProcessNewPropertyListing::dispatch(
            $property,
            $streetInHebrew,
            $data->building_number !== null ? (string) $data->building_number : null,
            $normalizedAdditionalInfo !== '' ? $normalizedAdditionalInfo : null,
            app()->getLocale() === 'he' ? 'he' : 'en',
        );

        return redirect()->route('properties.index')->success(__('message.propertyCreatedSuccessfully'));
    }

    /**
     * Resolves additional info for immediate save without calling the translation API.
     * When the user provides a single additional_info field, stores the same text in both
     * languages. Translation runs asynchronously via ProcessNewPropertyListing job.
     *
     * @return array{en: string, he: string}|null
     */
    protected function resolveAdditionalInfoForImmediateSave(
        ?string $additionalInfo,
        ?string $additionalInfoEn,
        ?string $additionalInfoHe,
    ): ?array {
        $normalizedAdditionalInfo = is_string($additionalInfo) ? trim($additionalInfo) : '';

        if ($normalizedAdditionalInfo !== '') {
            return [
                'en' => $normalizedAdditionalInfo,
                'he' => $normalizedAdditionalInfo,
            ];
        }

        $fallbackAdditionalInfo = array_filter([
            'en' => is_string($additionalInfoEn) ? trim($additionalInfoEn) : null,
            'he' => is_string($additionalInfoHe) ? trim($additionalInfoHe) : null,
        ], fn (?string $value): bool => is_string($value) && $value !== '');

        if ($fallbackAdditionalInfo === []) {
            return null;
        }

        if (! isset($fallbackAdditionalInfo['en']) && isset($fallbackAdditionalInfo['he'])) {
            $fallbackAdditionalInfo['en'] = $fallbackAdditionalInfo['he'];
        }

        if (! isset($fallbackAdditionalInfo['he']) && isset($fallbackAdditionalInfo['en'])) {
            $fallbackAdditionalInfo['he'] = $fallbackAdditionalInfo['en'];
        }

        return [
            'en' => $fallbackAdditionalInfo['en'],
            'he' => $fallbackAdditionalInfo['he'],
        ];
    }

    /**
     * Display the specified resource.
     */
    public function edit(Property $property)
    {
        $this->authorize('update', $property);

        $property->loadMissing(['media']);
        $property->setRelation('user', null);

        return Inertia::render('properties/Edit', [
            'property' => PropertyData::fromModel($property)
                ->except('reported_tivuch_fee_at'),
            'options' => $this->formOptions(),
            'lifecycle' => $this->propertyLifecycleInfo($property),
        ]);
    }

    /**
     * @return array{posted_at: string, taken: bool, next_action: string, next_action_date: string, days_remaining: int}
     */
    protected function propertyLifecycleInfo(Property $property): array
    {
        $today = now()->startOfDay();

        if ($property->taken && $property->taken_at) {
            $deletionDate = $property->taken_at->copy()->addDays(14)->startOfDay();
            $daysRemaining = max(0, (int) $today->diffInDays($deletionDate, false));

            return [
                'posted_at' => $property->created_at->toDateTimeString(),
                'taken' => true,
                'next_action' => 'deletion',
                'next_action_date' => $deletionDate->toDateTimeString(),
                'days_remaining' => $daysRemaining,
            ];
        }

        $takenDate = $property->created_at->copy()->addDays(30)->startOfDay();
        $daysRemaining = max(0, (int) $today->diffInDays($takenDate, false));

        return [
            'posted_at' => $property->created_at->toDateTimeString(),
            'taken' => false,
            'next_action' => 'marked_as_taken',
            'next_action_date' => $takenDate->toDateTimeString(),
            'days_remaining' => $daysRemaining,
        ];
    }

    public function myProperties(Request $request)
    {
        abort_if(! Auth::check(), 404);

        $properties = Property::query()
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->get()
            ->map(fn (Property $property) => [
                'id' => $property->id,
                'street' => $property->street,
                'building_number' => $property->building_number,
                'floor' => $property->floor,
                'bedrooms' => $property->bedrooms,
                'type' => $property->type?->value,
                'taken' => $property->taken,
                'taken_at' => $property->taken_at?->toDateTimeString(),
                'reported_taken_at' => $property->reported_taken_at?->toDateTimeString(),
                'created_at' => $property->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('properties/MyProperties', [
            'properties' => $properties,
        ]);
    }

    public function markAsTaken(MarkPropertyAsTakenRequest $request, Property $property, PropertyStatRecorder $propertyStatRecorder): RedirectResponse
    {
        if ($property->user_id !== $request->user()->id && ! $request->user()->is_admin) {
            abort(403);
        }

        if (! $property->taken) {
            $property->forceFill([
                'taken' => true,
                'taken_at' => now(),
            ])->save();
        }

        $validated = $request->validated();

        $propertyStatRecorder->recordTaken($property->fresh(), [
            'how_got_taken' => $validated['how_got_taken'] ?? null,
            'price_taken_at' => $validated['price_taken_at'] ?? null,
        ]);

        $property->loadMissing('user');
        if ($property->user?->email) {
            $address = trim($property->street.($property->building_number ? ' '.$property->building_number : ''));
            Mail::to($property->user->email)->queue(new PropertyListingStatusChange(
                $property->user->name,
                $address,
                'marked_as_taken',
                'manually',
            ));
        }

        return back()->success('Property marked as taken');
    }

    public function repost(Request $request, Property $property): RedirectResponse
    {
        if ($property->user_id !== $request->user()->id && ! $request->user()->is_admin) {
            abort(403);
        }

        if ($property->taken) {
            $property->forceFill([
                'taken' => false,
                'taken_at' => null,
                'taken_warning_sent_at' => null,
                'reported_taken_at' => null,
                'created_at' => now(),
            ])->save();
        }

        return back()->success('Property reposted successfully');
    }

    public function reportTaken(Request $request, Property $property): RedirectResponse
    {
        // Property owners cannot report their own property
        if ($request->user()?->id === $property->user_id) {
            return back()->error(__('message.youCannotReportYourOwnPropertyAsTaken'));
        }

        // If already reported or already taken, silently succeed (no duplicate email and same response)
        if ($property->reported_taken_at !== null || $property->taken) {
            return back()->success(__('message.propertyReportedAsTakenSuccessfully'));
        }

        $property->forceFill(['reported_taken_at' => now()])->save();

        $property->loadMissing('user');
        if ($property->user?->email) {
            Mail::to($property->user->email)->queue(new PropertyReportedTaken($property));
        }

        return back()->success(__('message.propertyReportedAsTakenSuccessfully'));
    }

    public function reportTivuchFee(Request $request, Property $property): RedirectResponse
    {
        if ($request->user()?->id === $property->user_id) {
            return back()->error(__('message.youCannotReportYourOwnPropertyAsHavingATivuchFee'));
        }

        if ($property->reported_tivuch_fee_at !== null || $property->tivuch_fee) {
            return back()->success(__('message.propertyReportedAsHavingATivuchFeeSuccessfully'));
        }

        $property->forceFill(['reported_tivuch_fee_at' => now()])->save();

        Mail::to('info@tivuchfree.com')->locale('en')->queue(new PropertyReportedTivuchFee($property));

        return back()->success(__('message.propertyReportedAsHavingATivuchFeeSuccessfully'));
    }

    public function cancelReportTaken(Request $request, Property $property): RedirectResponse
    {
        if ($property->user_id !== $request->user()->id) {
            abort(403);
        }

        $property->forceFill(['reported_taken_at' => null])->save();

        return back()->success(__('message.reportCancelledSuccessfully'));
    }

    public function confirmReportedTakenModal(Property $property)
    {
        $this->authorize('update', $property);
        $this->ensureActiveReportedTaken($property);

        return Inertia::modal('properties/ConfirmReportedTaken', [
            'propertyId' => $property->id,
        ])->baseRoute('properties.edit', $property);
    }

    public function confirmReportedTaken(Property $property, PropertyStatRecorder $propertyStatRecorder): RedirectResponse
    {
        $this->authorize('update', $property);
        $this->ensureActiveReportedTaken($property);

        $property->forceFill([
            'taken' => true,
            'taken_at' => now(),
            'reported_taken_at' => null,
        ])->save();

        $propertyStatRecorder->recordTaken($property->fresh());

        $property->loadMissing('user');
        if ($property->user?->email) {
            $address = trim($property->street.($property->building_number ? ' '.$property->building_number : ''));
            Mail::to($property->user->email)->queue(new PropertyListingStatusChange(
                $property->user->name,
                $address,
                'marked_as_taken',
                'manually',
            ));
        }

        return redirect()->route('properties.edit', $property)->success('Property marked as taken');
    }

    public function keepAvailableModal(Property $property)
    {
        $this->authorize('update', $property);
        $this->ensureActiveReportedTaken($property);

        return Inertia::modal('properties/KeepPropertyAvailable', [
            'propertyId' => $property->id,
        ])->baseRoute('properties.edit', $property);
    }

    public function keepAvailable(Property $property): RedirectResponse
    {
        $this->authorize('update', $property);
        $this->ensureActiveReportedTaken($property);

        $property->forceFill(['reported_taken_at' => null])->save();

        return redirect()->route('properties.edit', $property)->success(__('message.reportCancelledSuccessfully'));
    }

    protected function ensureActiveReportedTaken(Property $property): void
    {
        abort_unless($property->reported_taken_at !== null && ! $property->taken, 404);
    }

    public function destroyMyProperty(Request $request, Property $property): RedirectResponse
    {
        if ($property->user_id !== $request->user()->id) {
            abort(403);
        }

        $property->loadMissing('user');
        if ($property->user?->email) {
            $address = trim($property->street.($property->building_number ? ' '.$property->building_number : ''));
            Mail::to($property->user->email)->queue(new PropertyListingStatusChange(
                $property->user->name,
                $address,
                'deleted',
                'manually',
            ));
        }

        Property::destroy($property->getKey());

        return redirect()->route('my-properties.index')->success(__('message.propertyDeletedSuccessfully'));
    }

    public function show(Request $request, Property $property)
    {
        if ($property->taken || $property->tivuch_fee) {
            abort(404);
        }

        defer(fn () => $property->increment('views'));
        $property->loadMissing(['media']);

        $isMapView = $request->query('view') === 'map';

        return Inertia::modal('properties/Show', [
            'property' => PropertyData::fromModel($property)
                ->except('user', 'user_id', 'taken', 'lon', 'lat', 'reported_taken_at', 'reported_tivuch_fee_at')
                ->toArray(),
        ])->baseRoute('properties.index', $isMapView ? ['view' => 'map'] : []);
    }

    public function images(Property $property): JsonResponse
    {
        $this->authorize('update', $property);

        return response()->json([
            'images' => $this->propertyImagesPayload($property),
        ]);
    }

    public function storeImage(Request $request, Property $property): JsonResponse
    {
        $this->authorize('update', $property);

        $validated = Validator::make($request->all(), [
            'image' => ['required', 'image', 'max:10240'],
        ])->validate();

        $image = $validated['image'];

        $currentCount = (int) ($property->getFirstMedia('main_image') ? 1 : 0)
            + $property->getMedia('images')->count();

        if ($currentCount >= 6) {
            throw ValidationException::withMessages([
                'image' => 'You can upload up to 6 images.',
            ]);
        }

        if ($property->getFirstMedia('main_image')) {
            $property->addMedia($image)->toMediaCollection('images');
        } else {
            $property->addMedia($image)->toMediaCollection('main_image');
        }

        return response()->json([
            'images' => $this->propertyImagesPayload($property),
        ]);
    }

    public function destroyImage(Property $property, Media $media): JsonResponse
    {
        $this->authorize('update', $property);

        $belongsToProperty = $media->model_type === $property->getMorphClass()
            && (string) $media->model_id === (string) $property->getKey()
            && in_array($media->collection_name, ['main_image', 'images'], true);

        if (! $belongsToProperty) {
            abort(404);
        }

        $wasMainImage = $media->collection_name === 'main_image';

        $media->delete();

        if ($wasMainImage) {
            $nextMain = $property->media()
                ->where('collection_name', 'images')
                ->orderBy('order_column')
                ->orderBy('id')
                ->first();

            if ($nextMain) {
                $nextMain->move($property, 'main_image');
            }
        }

        return response()->json([
            'images' => $this->propertyImagesPayload($property),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Property $property)
    {
        $this->authorize('update', $property);

        $originalAdditionalInfoEn = $property->getTranslation('additional_info', 'en', false);
        $originalAdditionalInfoHe = $property->getTranslation('additional_info', 'he', false);

        $resolvedStreetId = $this->resolveStreetIdForUpdate($request, $property);

        if ($resolvedStreetId !== null) {
            $request->merge([
                'street' => $resolvedStreetId,
            ]);
        }

        if (is_numeric($request->input('street'))) {
            $data = PropertyFormData::validateAndCreate($request);

            Validator::make([
                'neighbourhoods' => $data->neighbourhoods,
                'street' => $data->street,
                'floor' => $data->floor,
            ], [
                'neighbourhoods' => ['required', 'array', 'min:1', 'max:3'],
                'neighbourhoods.*' => ['required', 'integer', Rule::exists('neighbourhoods', 'id'), 'distinct'],
                'street' => ['required', 'integer', 'exists:streets,id'],
                'floor' => ['required', 'numeric', 'decimal:0,1'],
            ])->validate();

            $streetInHebrew = Street::query()
                ->find($data->street)
                ?->getTranslation('name', 'he');

            if (! is_string($streetInHebrew) || $streetInHebrew === '') {
                throw ValidationException::withMessages([
                    'street' => 'Please select a valid street.',
                ]);
            }

            if ($data->type === PropertyLeaseType::LongTerm) {
                $data->available_to = null;
            }

            $normalizedAdditionalInfo = is_string($data->additional_info) ? trim($data->additional_info) : '';

            DB::transaction(function () use ($data, $property, $request, $streetInHebrew): void {
                $additionalInfo = $this->resolveAdditionalInfoForImmediateSave(
                    $data->additional_info,
                    $data->additional_info_en,
                    $data->additional_info_he,
                );

                $property->forceFill([
                    'contact_name' => $data->contact_name,
                    'contact_phone' => $data->contact_phone,
                    'contact_phone_2' => $data->contact_phone_2,
                    'neighbourhoods' => array_values(array_unique(array_map(static fn (int $id): int => $id, $data->neighbourhoods))),
                    'price' => $data->price,
                    'building_number' => $data->building_number,
                    'street' => $streetInHebrew,
                    'lat' => null,
                    'lon' => null,
                    'floor' => $data->floor,
                    'type' => $data->type,
                    'available_from' => $data->available_from,
                    'available_to' => $data->available_to,
                    'bedrooms' => $data->bedrooms,
                    'square_meter' => $data->square_meter,
                    'furnished' => $data->furnished,
                    'bathrooms' => $data->bathrooms,
                    'access' => $data->access,
                    'kitchen_dining_room' => $data->kitchen_dining_room,
                    'porch_garden' => $data->porch_garden,
                    'succah_porch' => $data->succah_porch,
                    'air_conditioning' => $data->air_conditioning,
                    'apartment_condition' => $data->apartment_condition,
                    'additional_info' => $additionalInfo === [] ? null : $additionalInfo,
                    'has_dud_shemesh' => $data->has_dud_shemesh,
                    'has_machsan' => $data->has_machsan,
                    'has_parking_spot' => $data->has_parking_spot,
                ])->save();

                $this->syncUploadedImages(
                    property: $property,
                    userId: $request->user()->id,
                    tempUploadId: $data->temp_upload_id,
                    imageMediaIds: $data->image_media_ids,
                    mainImageMediaId: $data->main_image_media_id,
                );
            });

            GeocodeProperty::dispatch(
                $property,
                $streetInHebrew,
                $data->building_number !== null ? (string) $data->building_number : null,
            );

            if ($normalizedAdditionalInfo !== '') {
                $sourceLocale = app()->getLocale() === 'he' ? 'he' : 'en';

                $previousSourceText = $sourceLocale === 'he'
                    ? (is_string($originalAdditionalInfoHe) ? trim($originalAdditionalInfoHe) : '')
                    : (is_string($originalAdditionalInfoEn) ? trim($originalAdditionalInfoEn) : '');

                if ($normalizedAdditionalInfo !== $previousSourceText) {
                    $freshProperty = $property->fresh();

                    if ($freshProperty) {
                        TranslatePropertyAdditionalInfo::dispatch($freshProperty, $normalizedAdditionalInfo, $sourceLocale);
                    }
                }
            }

            return redirect()->route('properties.edit', $property)->success('Property updated successfully');
        }

        $validated = Validator::make($request->all(), [
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['required', 'string', 'max:255'],
            'contact_phone_2' => ['nullable', 'string', 'max:255'],
            'neighbourhoods' => ['required', 'array', 'min:1', 'max:3'],
            'neighbourhoods.*' => ['required', 'integer', Rule::exists('neighbourhoods', 'id'), 'distinct'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'street' => ['required', 'string', 'max:255'],
            'building_number' => ['nullable'],
            'floor' => ['required', 'numeric', 'decimal:0,1'],
            'type' => ['required', Rule::enum(PropertyLeaseType::class)],
            'available_from' => ['required', 'date'],
            'available_to' => ['nullable', 'date', 'after_or_equal:available_from'],
            'bedrooms' => ['required', 'numeric', 'min:0', 'max:10'],
            'square_meter' => ['nullable', 'numeric', 'min:0'],
            'furnished' => ['required', Rule::enum(PropertyFurnished::class)],
            'bathrooms' => ['nullable', 'numeric', 'min:0'],
            'access' => ['nullable', Rule::enum(PropertyAccess::class)],
            'kitchen_dining_room' => ['nullable', Rule::enum(PropertyKitchenDiningRoom::class)],
            'porch_garden' => ['nullable', Rule::enum(PropertyPorchGarden::class)],
            'succah_porch' => ['boolean'],
            'air_conditioning' => ['nullable', Rule::enum(PropertyAirConditioning::class)],
            'apartment_condition' => ['nullable', Rule::enum(PropertyApartmentCondition::class)],
            'additional_info' => ['nullable', 'string'],
            'has_dud_shemesh' => ['boolean'],
            'has_machsan' => ['boolean'],
            'has_parking_spot' => ['boolean'],
        ])->validate();

        if ($validated['type'] === PropertyLeaseType::LongTerm->value) {
            $validated['available_to'] = null;
        }

        $normalizedAdditionalInfo = is_string($validated['additional_info'] ?? null)
            ? trim($validated['additional_info'])
            : '';

        DB::transaction(function () use ($property, $validated): void {
            $additionalInfo = $this->resolveAdditionalInfoForImmediateSave(
                $validated['additional_info'] ?? null,
                null,
                null,
            );

            $property->forceFill([
                'contact_name' => $validated['contact_name'] ?? null,
                'contact_phone' => $validated['contact_phone'],
                'contact_phone_2' => $validated['contact_phone_2'] ?? null,
                'neighbourhoods' => array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $validated['neighbourhoods']))),
                'price' => $validated['price'] ?? null,
                'street' => $validated['street'],
                'building_number' => $validated['building_number'] ?? null,
                'lat' => null,
                'lon' => null,
                'floor' => (float) $validated['floor'],
                'type' => $validated['type'],
                'available_from' => $validated['available_from'],
                'available_to' => $validated['available_to'],
                'bedrooms' => (float) $validated['bedrooms'],
                'square_meter' => $validated['square_meter'] ?? null,
                'furnished' => $validated['furnished'],
                'bathrooms' => $validated['bathrooms'] ?? null,
                'access' => $validated['access'] ?? null,
                'kitchen_dining_room' => $validated['kitchen_dining_room'] ?? null,
                'porch_garden' => $validated['porch_garden'] ?? null,
                'succah_porch' => (bool) ($validated['succah_porch'] ?? false),
                'air_conditioning' => $validated['air_conditioning'] ?? null,
                'apartment_condition' => $validated['apartment_condition'] ?? null,
                'additional_info' => $additionalInfo === [] ? null : $additionalInfo,
                'has_dud_shemesh' => (bool) ($validated['has_dud_shemesh'] ?? false),
                'has_machsan' => (bool) ($validated['has_machsan'] ?? false),
                'has_parking_spot' => (bool) ($validated['has_parking_spot'] ?? false),
            ])->save();
        });

        GeocodeProperty::dispatch(
            $property,
            $validated['street'],
            isset($validated['building_number']) ? (string) $validated['building_number'] : null,
        );

        if ($normalizedAdditionalInfo !== '') {
            $sourceLocale = app()->getLocale() === 'he' ? 'he' : 'en';

            $previousSourceText = $sourceLocale === 'he'
                ? (is_string($originalAdditionalInfoHe) ? trim($originalAdditionalInfoHe) : '')
                : (is_string($originalAdditionalInfoEn) ? trim($originalAdditionalInfoEn) : '');

            if ($normalizedAdditionalInfo !== $previousSourceText) {
                $freshProperty = $property->fresh();

                if ($freshProperty) {
                    TranslatePropertyAdditionalInfo::dispatch($freshProperty, $normalizedAdditionalInfo, $sourceLocale);
                }
            }
        }

        return redirect()->route('properties.edit', $property)->success('Property updated successfully');
    }

    protected function resolveStreetIdForUpdate(Request $request, Property $property): ?int
    {
        $streetInput = $request->input('street');

        if (is_numeric($streetInput)) {
            return (int) $streetInput;
        }

        $streetName = null;

        if (is_string($streetInput) && $streetInput !== '') {
            $streetName = $streetInput;
        } elseif ($property->street !== '') {
            $streetName = $property->street;
        }

        if (! is_string($streetName) || $streetName === '') {
            return null;
        }

        $requestedNeighbourhoods = $request->input('neighbourhoods');
        $neighbourhoods = is_array($requestedNeighbourhoods)
            ? array_values(array_filter($requestedNeighbourhoods, static fn (mixed $value): bool => is_numeric($value)))
            : [];

        if ($neighbourhoods === []) {
            $neighbourhoods = is_array($property->neighbourhoods)
                ? array_values(array_filter($property->neighbourhoods, static fn (mixed $value): bool => is_numeric($value)))
                : [];
        }

        return Street::query()
            ->when($neighbourhoods !== [], static fn ($query) => $query->whereIn('neighbourhood_id', $neighbourhoods))
            ->where(function ($query) use ($streetName): void {
                $query
                    ->where('name->he', $streetName)
                    ->orWhere('name->en', $streetName);
            })
            ->value('id');
    }

    /**
     * @param  array<int, mixed>|null  $imageMediaIds
     */
    protected function syncUploadedImages(
        Property $property,
        int $userId,
        ?int $tempUploadId,
        ?array $imageMediaIds,
        ?int $mainImageMediaId,
    ): void {
        $mediaIds = collect($imageMediaIds ?? [])
            ->map(static fn (mixed $mediaId): int => (int) $mediaId)
            ->filter(static fn (int $mediaId): bool => $mediaId > 0)
            ->unique()
            ->values()
            ->all();

        if (! $tempUploadId || $mediaIds === []) {
            return;
        }

        $tempUpload = TempUpload::query()
            ->whereKey($tempUploadId)
            ->where('user_id', $userId)
            ->first();

        if (! $tempUpload) {
            throw ValidationException::withMessages([
                'temp_upload_id' => 'Invalid upload session.',
            ]);
        }

        $mediaItems = $tempUpload->media()
            ->where('collection_name', 'images')
            ->whereIn('id', $mediaIds)
            ->get()
            ->keyBy('id');

        if ($mediaItems->count() !== count($mediaIds)) {
            throw ValidationException::withMessages([
                'image_media_ids' => 'One or more images are missing.',
            ]);
        }

        $mainId = $mainImageMediaId ? (int) $mainImageMediaId : $mediaIds[0];

        if (! in_array($mainId, $mediaIds, true)) {
            throw ValidationException::withMessages([
                'main_image_media_id' => 'Main image must be one of the uploaded images.',
            ]);
        }

        $mainMedia = $mediaItems->get($mainId);

        if (! $mainMedia) {
            throw ValidationException::withMessages([
                'main_image_media_id' => 'Main image is missing.',
            ]);
        }

        $property->clearMediaCollection('main_image');
        $property->clearMediaCollection('images');

        $mainMedia->move($property, 'main_image');

        $order = 1;
        foreach ($mediaIds as $mediaId) {
            if ($mediaId === $mainId) {
                continue;
            }

            $media = $mediaItems->get($mediaId);

            if (! $media) {
                continue;
            }

            $moved = $media->move($property, 'images');

            $moved->update([
                'order_column' => $order,
            ]);

            $order++;
        }

        TempUpload::destroy($tempUpload->getKey());
    }

    protected function formOptions(): PropertyFormOptionsData
    {
        return PropertyFormOptionsData::fromEnums(
            Neighbourhood::optionData(),
            PropertyLeaseType::cases(),
            PropertyFurnished::cases(),
            PropertyAccess::cases(),
            PropertyKitchenDiningRoom::cases(),
            PropertyPorchGarden::cases(),
            PropertyAirConditioning::cases(),
            PropertyApartmentCondition::cases(),
        );
    }

    /**
     * @return array<int, array{id: int, name: string, url: string, is_main: bool}>
     */
    protected function propertyImagesPayload(Property $property): array
    {
        $property->load('media');

        $payload = [];

        $mainImage = $property->getFirstMedia('main_image');

        if ($mainImage) {
            $payload[] = [
                'id' => $mainImage->id,
                'name' => $mainImage->name,
                'url' => $mainImage->getUrl(),
                'is_main' => true,
            ];
        }

        $additionalImages = $property->getMedia('images')
            ->sortBy('order_column')
            ->values();

        foreach ($additionalImages as $image) {
            $payload[] = [
                'id' => $image->id,
                'name' => $image->name,
                'url' => $image->getUrl(),
                'is_main' => false,
            ];
        }

        return $payload;
    }

    /**
     * @param  array<int, int>  $neighbourhoods
     * @return array<int, array{id: int, name: string}>
     */
    protected function streetOptions(array $neighbourhoods = []): array
    {
        if ($neighbourhoods === []) {
            return [];
        }

        $locale = app()->getLocale();
        $neighbourhoodIds = array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $neighbourhoods)));

        return Street::query()
            ->whereIn('neighbourhood_id', $neighbourhoodIds, 'and', false)
            ->get()
            ->map(function (Street $street) use ($locale): array {
                $localizedName = $street->getTranslation('name', $locale, false);

                if (! is_string($localizedName) || $localizedName === '') {
                    $localizedName = $street->getTranslation('name', 'he');
                }

                return [
                    'id' => $street->id,
                    'name' => $localizedName,
                ];
            })
            ->unique('name')
            ->sortBy('name')
            ->values()
            ->all();
    }
}
