<?php

namespace App\Services;

use App\Models\Restaurant;
use Illuminate\Support\Arr;

class RestaurantSettingsService
{
    public function get(): Restaurant
    {
        return Restaurant::current();
    }

    public function update(array $data): Restaurant
    {
        $restaurant = $this->get();

        // Top-level restaurant columns update normally — these are
        // real columns, not part of the settings JSON blob.
        $restaurant->fill(Arr::only($data, ['name', 'address', 'contact_phone', 'contact_email', 'logo_url']));

        $currentSettings = $restaurant->settings ?? [];
        $incomingSettings = $this->extractSettingsFromRequest($data);

        $restaurant->settings = array_replace_recursive($currentSettings, $incomingSettings);
        $restaurant->save();

        return $restaurant->fresh();
    }
    
    protected function extractSettingsFromRequest(array $data): array
    {
        $settings = [];

        if (array_key_exists('tax_rate_percent', $data)) $settings['taxRatePercent'] = $data['tax_rate_percent'];
        if (array_key_exists('tax_after_discount', $data)) $settings['taxAfterDiscount'] = $data['tax_after_discount'];
        if (array_key_exists('cashier_discount_limit_percent', $data)) $settings['cashierDiscountLimitPercent'] = $data['cashier_discount_limit_percent'];
        if (array_key_exists('tables_need_cleaning', $data)) $settings['tablesNeedCleaning'] = $data['tables_need_cleaning'];
        if (array_key_exists('guest_ordering', $data)) $settings['guestOrdering'] = $data['guest_ordering'];
        if (array_key_exists('currency', $data)) $settings['currency'] = $data['currency'];
        if (array_key_exists('receipt_paper_width', $data)) $settings['receiptPaperWidth'] = $data['receipt_paper_width'];

        return $settings;
    }
}
