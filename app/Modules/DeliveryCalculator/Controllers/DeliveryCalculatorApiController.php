<?php

namespace App\Modules\DeliveryCalculator\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Models\ZonePrice;
use App\Modules\DeliveryCalculator\Services\DeliveryPriceService;
use App\Services\ZoneBatchDiscountService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class DeliveryCalculatorApiController extends Controller
{
    private DeliveryPriceService $priceService;

    private ZoneBatchDiscountService $batchDiscount;

    public function __construct(
        DeliveryPriceService $priceService,
        ZoneBatchDiscountService $batchDiscount,
    ) {
        $this->priceService = $priceService;
        $this->batchDiscount = $batchDiscount;
    }

    public function calculatePrice(Request $request): JsonResponse
    {
        $client = $request->attributes->get('client');

        $validated = $request->validate([
            'pickup_address' => 'required',
            'dropoff_address' => 'required|string|max:500',
        ]);

        if (is_array($validated['pickup_address'])) {
            $request->validate([
                'pickup_address' => 'array|min:1|max:10',
                'pickup_address.*' => 'required|string|max:500',
            ]);

            $result = $this->priceService->processMultiPickupCalculation(
                $validated['pickup_address'],
                $validated['dropoff_address']
            );

            if (isset($result['error'])) {
                return response()->json([
                    'success' => false,
                    'error' => $result['error'],
                    'message' => 'Failed to calculate delivery price'
                ], 400);
            }

            // Apply client fixed zone rates to each pickup if set
            if ($client && isset($result['pickups'])) {
                $deliveryZone = $result['delivery']['zone'] ?? null;
                $fixedRate = $deliveryZone ? $client->getZoneRate($deliveryZone) : null;
                if ($fixedRate !== null) {
                    $quote = $this->batchDiscount->apply($client, $deliveryZone, (float) $fixedRate);
                    $ratePerPickup = $quote['price'];

                    foreach ($result['pickups'] as &$pickup) {
                        $pickup['delivery_fee'] = $ratePerPickup;
                    }
                    unset($pickup);
                    $result['summary']['total_delivery_fee'] = $ratePerPickup * count($result['pickups']);
                    $result['summary']['batch_discount_percent'] = $quote['zone_discount_percent'];
                }
            }

            return response()->json([
                'success' => true,
                'data' => $result
            ], 200);
        }

        $request->validate([
            'pickup_address' => 'string|max:500',
        ]);

        $result = $this->priceService->processDeliveryCalculation(
            $validated['pickup_address'],
            $validated['dropoff_address']
        );

        if (isset($result['error'])) {
            return response()->json([
                'success' => false,
                'error' => $result['error'],
                'message' => 'Failed to calculate delivery price'
            ], 400);
        }

        $fixedRate = $client ? $client->getZoneRate($result['delivery_zone']) : null;
        $deliveryFee = $fixedRate ?? $result['delivery_fee'];

        // Quote the batch discount too, otherwise the quote and the eventual
        // charge disagree for a client already sending to this zone.
        $quote = $this->batchDiscount->apply(
            $fixedRate !== null ? $client : null,
            $result['delivery_zone'],
            (float) $deliveryFee,
        );
        $deliveryFee = $quote['price'];

        return response()->json([
            'success' => true,
            'data' => [
                'pickup' => [
                    'address' => $result['pickup'],
                    'formatted_address' => $result['pickup_formatted'] ?? $result['pickup'],
                    'zone' => $result['pickup_zone']
                ],
                'delivery' => [
                    'address' => $result['delivery'],
                    'formatted_address' => $result['delivery_formatted'] ?? $result['delivery'],
                    'zone' => $result['delivery_zone']
                ],
                'distance_km' => (float) number_format($result['distance_km'], 2, '.', ''),
                'delivery_fee' => $deliveryFee,
                'batch_discount' => $quote['zone_discount_percent'] === null ? null : [
                    'percent' => (float) $quote['zone_discount_percent'],
                    'amount' => (float) $quote['zone_discount_amount'],
                    'base_price' => (float) $quote['base_price'],
                    'orders_in_zone' => $quote['zone_batch_size'],
                    'reason' => $quote['evaluation']['reason'],
                ],
                'currency' => 'NGN'
            ]
        ], 200);
    }

    public function quickQuote(Request $request): JsonResponse
    {
        $client = $request->attributes->get('client');

        $validated = $request->validate([
            'pickup_address' => 'required|string|max:500',
            'dropoff_address' => 'required|string|max:500',
        ]);

        $result = $this->priceService->processDeliveryCalculation(
            $validated['pickup_address'],
            $validated['dropoff_address']
        );

        if (isset($result['error'])) {
            return response()->json([
                'success' => false,
                'error' => $result['error']
            ], 400);
        }

        $fixedRate = $client ? $client->getZoneRate($result['delivery_zone']) : null;
        $deliveryFee = $fixedRate ?? $result['delivery_fee'];

        $quote = $this->batchDiscount->apply(
            $fixedRate !== null ? $client : null,
            $result['delivery_zone'],
            (float) $deliveryFee,
        );

        return response()->json([
            'success' => true,
            'delivery_fee' => $quote['price'],
            'batch_discount_percent' => $quote['zone_discount_percent'],
            'distance_km' => (float) number_format($result['distance_km'], 2, '.', ''),
            'currency' => 'NGN'
        ], 200);
    }

    /**
     * Zoning pricing: for one pickup location, the delivery fee to every zone.
     */
    public function zoningPrice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pickup_address' => 'required|string|max:500',
        ]);

        // Each zone has a fixed centre point so pricing is deterministic (no
        // per-request geocoding of an ambiguous area name). `area` is the label
        // used for zone detection and the delivery-address premium rules.
        $zonePoints = [
            ['code' => 'A', 'zone' => 'Zone A', 'title' => 'Mainland — Ikeja & Alimosho', 'area' => 'Ikeja', 'lat' => 6.6018, 'lng' => 3.3515, 'areas' => 'Ikeja, Allen, Alausa, Oregun, Opebi, Agege, Dopemu, Ogba, Omole, Iju, Abule Egba, Ikotun, Egbeda, Idimu, Igando, Ayobo, Ipaja, Akowonjo, Alagbado, Gowon Estate'],
            ['code' => 'B', 'zone' => 'Zone B', 'title' => 'Mainland — Ketu & Gbagada', 'area' => 'Gbagada', 'lat' => 6.5485, 'lng' => 3.3897, 'areas' => 'Ketu, Alapere, Ojota, Ogudu, Kosofe, Maryland, Mende, Gbagada, Magodo, Shangisha, Anthony, Palmgroove, Onipanu, Fadeyi, Shomolu, Bariga, Oworonshoki, Ilupeju, Mushin, Mile 12'],
            ['code' => 'C', 'zone' => 'Zone C', 'title' => 'Mainland — Yaba, Surulere & Ebute Metta', 'area' => 'Yaba', 'lat' => 6.5095, 'lng' => 3.3711, 'areas' => 'Yaba, Surulere, Ojuelegba, Lawanson, Costain, Eric Moore, Bode Thomas, Ebute Metta, Oyingbo, Ijora'],
            ['code' => 'D', 'zone' => 'Zone D', 'title' => 'Mainland — Festac & Mile 2', 'area' => 'Festac', 'lat' => 6.4668, 'lng' => 3.2870, 'areas' => 'Festac, Amuwo Odofin, Mile 2, Apple Junction, Ago Palace'],
            ['code' => 'E', 'zone' => 'Zone E', 'title' => 'Island — VI, Ikoyi & Lagos Island', 'area' => 'Victoria Island', 'lat' => 6.4281, 'lng' => 3.4219, 'areas' => 'Ikoyi, Banana Island, Parkview, Osborne, Falomo, Obalende, Victoria Island, Adeola Odeku, Ozumba Mbadiwe, Oniru, Lagos Island, Marina, CMS, Onikan, Balogun, Idumota'],
            ['code' => 'F', 'zone' => 'Zone F', 'title' => 'Island — Lekki Phase 1 & 2, VGC & Chevron', 'area' => 'Lekki Phase 1', 'lat' => 6.4433, 'lng' => 3.4731, 'areas' => 'Lekki Phase 1 & 2, Ikate, Elegushi, Ilasan, Osapa London, Igbo Efon, Idado, Agungi, VGC, Ikota, Chevron, Orchid Road'],
            ['code' => 'H', 'zone' => 'Zone H', 'title' => 'Interstate — Berger & Ojodu', 'area' => 'Ojodu Berger', 'lat' => 6.6386, 'lng' => 3.3836, 'areas' => 'Ojodu, Akiode, Berger, Ojodu Berger, Warewa, Arepo, Magboro'],
            ['code' => 'I', 'zone' => 'Zone I', 'title' => 'Interstate — Ikorodu', 'area' => 'Ikorodu', 'lat' => 6.6194, 'lng' => 3.5105, 'areas' => 'Ikorodu, Agric, Owutu, Ijede, Imota, Ibeshe'],
            ['code' => 'K', 'zone' => 'Zone K', 'title' => 'Island — Ajah & Alpha Beach', 'area' => 'Ajah', 'lat' => 6.4698, 'lng' => 3.5852, 'areas' => 'Ajah, Badore, Abraham Adesanya, Lekki Gardens, Alpha Beach'],
            ['code' => 'L', 'zone' => 'Zone L', 'title' => 'Mainland — Oshodi & Isolo', 'area' => 'Oshodi', 'lat' => 6.5547, 'lng' => 3.3417, 'areas' => 'Oshodi, Bolade, Shogunle, Isolo, Okota, Ejigbo, Cele, Ajao Estate, Bucknor'],
        ];

        $pickup = $validated['pickup_address'];
        $pickupGeo = $this->priceService->geocodeAddress($pickup);
        if (! $pickupGeo) {
            return response()->json([
                'success' => false,
                'message' => 'Could not resolve the pickup location. Try a more specific area name.',
            ], 422);
        }

        $pickupZone = \App\Modules\DeliveryCalculator\Helpers\ZoneDetector::detectZone($pickup);
        if ($pickupZone === 'Unknown Zone') {
            $pickupZone = \App\Modules\DeliveryCalculator\Helpers\ZoneDetector::detectZone($pickupGeo['formatted_address']);
        }
        $pickupZone = $pickupZone === 'Unknown Zone' ? null : $pickupZone;

        // Prices the admin has already saved for this pickup zone.
        $saved = $pickupZone
            ? ZonePrice::where('pickup_zone', $pickupZone)->pluck('price', 'delivery_zone')
            : collect();

        $zones = [];
        foreach ($zonePoints as $zone) {
            $destination = ['lat' => $zone['lat'], 'lng' => $zone['lng']];
            $distance = $this->priceService->resolveDistanceKm($pickupGeo, $destination);
            $calculated = $distance === null
                ? null
                : $this->priceService->calculatePrice($distance, $pickupZone ?? $zone['zone'], $zone['zone'], $zone['area'])['delivery_fee'];
            $savedPrice = $saved->has($zone['zone']) ? (float) $saved->get($zone['zone']) : null;

            $zones[] = [
                'code' => $zone['code'],
                'zone' => $zone['zone'],
                'title' => $zone['title'],
                'area' => $zone['area'],
                'areas' => $zone['areas'],
                'distance_km' => $distance === null ? null : (float) number_format($distance, 2, '.', ''),
                'calculated_fee' => $calculated,
                'saved_price' => $savedPrice,
                'price' => $savedPrice ?? $calculated,
                'available' => $distance !== null,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'pickup' => [
                    'address' => $pickup,
                    'formatted_address' => $pickupGeo['formatted_address'],
                    'zone' => $pickupZone,
                ],
                'currency' => 'NGN',
                'zones' => $zones,
            ],
        ], 200);
    }

    /**
     * Save the admin-set delivery price from a pickup zone to each delivery zone.
     */
    public function saveZoningPrices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pickup_zone' => 'required|string|max:50',
            'prices' => 'required|array|min:1',
            'prices.*.delivery_zone' => 'required|string|max:50',
            'prices.*.price' => 'nullable|numeric|min:0',
        ]);

        $saved = 0;
        foreach ($validated['prices'] as $row) {
            if ($row['price'] === null || $row['price'] === '') {
                ZonePrice::where('pickup_zone', $validated['pickup_zone'])
                    ->where('delivery_zone', $row['delivery_zone'])
                    ->delete();
                continue;
            }

            ZonePrice::updateOrCreate(
                ['pickup_zone' => $validated['pickup_zone'], 'delivery_zone' => $row['delivery_zone']],
                ['price' => $row['price']],
            );
            $saved++;
        }

        return response()->json([
            'success' => true,
            'message' => "Saved prices for {$validated['pickup_zone']}",
            'saved' => $saved,
        ], 200);
    }

    public function getZones(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'zones' => [
                'Zone A' => [
                    'name' => 'Zone A',
                    'type' => 'Mainland',
                    'locations' => [
                        'Ikeja', 'Alausa', 'Allen', 'Opebi', 'Oregun', 'GRA Ikeja', 'Computer Village', 'Oba Akran',
                        'Agege', 'Dopemu', 'Pen Cinema', 'Mangoro',
                        'Ogba', 'Omole Phase 1', 'Omole Phase 2',
                        'Iju', 'Iju Ishaga', 'Iju Fagba', 'Ifako', 'Ijaiye', 'Fagba', 'Abule Egba',
                        'Ojokoro', 'Akute', 'Lambe', 'Ajuwon', 'Agbado',
                        'Ikotun', 'Egbeda', 'Idimu', 'Igando', 'Ayobo', 'Ipaja', 'Iyana Ipaja',
                        'Shasha', 'Akowonjo', 'Alagbado', 'Meiran', 'Gowon Estate',
                    ]
                ],
                'Zone B' => [
                    'name' => 'Zone B',
                    'type' => 'Mainland',
                    'locations' => [
                        'Ketu', 'Alapere', 'Ikosi',
                        'Ojota', 'Ogudu', 'Kosofe',
                        'Maryland', 'Mende', 'Mafoluku',
                        'Gbagada', 'Ifako Gbagada', 'Soluyi',
                        'Magodo', 'Magodo Phase 1', 'Magodo Phase 2', 'Shangisha',
                        'Anthony', 'Anthony Village', 'Palmgroove', 'Onipanu', 'Fadeyi',
                        'Shomolu', 'Bariga', 'Akoka', 'Oworonshoki',
                        'Ilupeju', 'Mushin', 'Ladipo',
                        'Mile 12',
                    ]
                ],
                'Zone C' => [
                    'name' => 'Zone C',
                    'type' => 'Mainland',
                    'locations' => [
                        'Yaba', 'Makoko', 'Tejuosho',
                        'Surulere', 'Itire', 'Lawanson', 'Ojuelegba', 'Iponri', 'Eric Moore', 'Bode Thomas',
                        'Ebute Metta', 'Oyingbo', 'Ijora',
                    ]
                ],
                'Zone D' => [
                    'name' => 'Zone D',
                    'type' => 'Mainland',
                    'locations' => [
                        'Festac', 'Amuwo Odofin', 'Mile 2', 'Apple Junction', 'Ago Palace',
                    ]
                ],
                'Zone E' => [
                    'name' => 'Zone E',
                    'type' => 'Island',
                    'locations' => [
                        'Ikoyi', 'Banana Island', 'Parkview', 'Dolphin Estate', 'Osborne', 'Falomo', 'Obalende',
                        'Victoria Island', 'VI', 'Adeola Odeku', 'Ahmadu Bello', 'Ozumba Mbadiwe', 'Oniru',
                        'Lagos Island', 'Marina', 'CMS', 'Broad Street', 'Onikan', 'Idumota', 'Balogun',
                    ]
                ],
                'Zone F' => [
                    'name' => 'Zone F',
                    'type' => 'Island',
                    'locations' => [
                        'Lekki', 'Lekki Phase 1', 'Lekki Phase 2', 'Ikate', 'Elegushi', 'Ilasan',
                        'VGC', 'Victoria Garden City', 'Ikota', 'Eti Osa',
                        'Chevron', 'Chevron Drive', 'Orchid Road',
                        'Osapa London', 'Igbo Efon', 'Idado', 'Agungi',
                    ]
                ],
                'Zone G' => [
                    'name' => 'Zone G',
                    'type' => 'Island',
                    'locations' => [
                        'Sangotedo', 'Monastery', 'Novare Mall', 'Awoyaya', 'Abijo',
                        'Epe', 'Ibeju Lekki', 'Bogije', 'Eleko', 'Dangote Refinery', 'Lekki Free Zone',
                    ]
                ],
                'Zone H' => [
                    'name' => 'Zone H',
                    'type' => 'Interstate',
                    'locations' => [
                        'Ojodu', 'Akiode', 'Berger', 'Ojodu Berger',
                        'Warewa', 'Arepo', 'Magboro',
                    ]
                ],
                'Zone I' => [
                    'name' => 'Zone I',
                    'type' => 'Interstate',
                    'locations' => [
                        'Ikorodu', 'Agric', 'Owutu', 'Ebute Ikorodu', 'Ijede', 'Imota', 'Ibeshe',
                        'Ota', 'Agbara', 'Lusada', 'Ijoko', 'Toll Gate',
                        'Ogijo',
                    ]
                ],
                'Zone J' => [
                    'name' => 'Zone J',
                    'type' => 'Mainland',
                    'locations' => [
                        'Satellite Town', 'Alaba', 'Ojo', 'Okokomaiko',
                        'Badagry', 'Ajangbadi', 'Iyana Iba',
                    ]
                ],
                'Zone K' => [
                    'name' => 'Zone K',
                    'type' => 'Island',
                    'locations' => [
                        'Ajah', 'Badore', 'Abraham Adesanya', 'Lekki Gardens',
                        'Alpha Beach',
                    ]
                ],
                'Zone L' => [
                    'name' => 'Zone L',
                    'type' => 'Mainland',
                    'locations' => [
                        'Oshodi', 'Bolade', 'Shogunle',
                        'Isolo', 'Okota', 'Ejigbo', 'Cele', 'Ajao Estate', 'Bucknor',
                        'Apapa', 'Ajegunle', 'Kirikiri', 'Orile', 'Tincan',
                    ]
                ],
            ]
        ], 200);
    }

    public function getPricingRules(): JsonResponse
    {
        $baseRate = $this->priceService->getConfig('base_rate', 2500);
        $perKmRate = $this->priceService->getConfig('per_km_rate', 100);
        $minimumCharge = $this->priceService->getConfig('minimum_charge', 2500);
        $interZoneSurcharge = $this->priceService->getConfig('inter_zone_surcharge', 1500);

        return response()->json([
            'success' => true,
            'pricing' => [
                'base_fee' => $baseRate,
                'minimum_charge' => $minimumCharge,
                'distance_pricing' => [
                    'type' => 'tiered',
                    'tiers' => [
                        ['from_km' => 0,  'to_km' => 10,  'rate_per_km' => round($perKmRate * 1.00, 2)],
                        ['from_km' => 10, 'to_km' => 20,  'rate_per_km' => round($perKmRate * 0.60, 2)],
                        ['from_km' => 20, 'to_km' => 35,  'rate_per_km' => round($perKmRate * 0.50, 2)],
                        ['from_km' => 35, 'to_km' => 50,  'rate_per_km' => round($perKmRate * 0.45, 2)],
                        ['from_km' => 50, 'to_km' => null, 'rate_per_km' => round($perKmRate * 0.40, 2)],
                    ]
                ],
                'adjustments' => [
                    'bridge_crossing' => [
                        'description' => 'Mainland to Island or Island to Mainland',
                        'fee' => $interZoneSurcharge
                    ],
                    'lekki_premium' => [
                        'description' => 'Delivery to Lekki, Ajah, or Sangotedo',
                        'fee' => 500
                    ],
                    'apapa_congestion' => [
                        'description' => 'Delivery to Apapa or Ajegunle',
                        'fee' => 1000
                    ],
                    'interstate' => [
                        'description' => 'Delivery to Mowe, Sango Ota, or Ota',
                        'fee' => 1000
                    ]
                ],
                'rounding' => 'Rounded to nearest 500 Naira',
                'currency' => 'NGN'
            ]
        ], 200);
    }

    public function healthCheck(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'service' => 'Waka Line Logistics Delivery Calculator API',
            'status' => 'operational',
            'version' => '1.0.0',
            'timestamp' => now()->toIso8601String()
        ], 200);
    }
}
