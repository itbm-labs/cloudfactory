<?php

namespace Database\Seeders\Demo;

use App\Demo\DemoImageScan;
use App\Models\Image;
use App\Models\ImageScan;
use App\Services\ImageScans;

/**
 * The vulnerability scans of the images (docs/image-scans.md). The schedule scanned the custom
 * image of the administrator on the website of Acme Ltd that runs it. Acme Ltd scanned its two
 * container images before it removed the website that ran them. "Stock sync" has no scan.
 */
class ImageScanSeeder extends AreaSeeder
{
    public function run(): void
    {
        $node = Image::where('name', 'Node.js app')->whereNull('customer_id')->firstOrFail();
        $this->scan($node, ImageScan::SCHEDULED, 2, $this->website('storefront.acme.example.com')->id);
        foreach (['Shop API' => 5, 'Product docs' => 9] as $name => $days) {
            $this->scan(Image::where('name', $name)->whereNotNull('customer_id')->firstOrFail(), ImageScan::MANUAL, $days, null);
        }
    }

    private function scan(Image $image, string $trigger, int $daysAgo, ?string $websiteId): void
    {
        $at = now()->subDays($daysAgo)->setTime(3, 12);
        $scan = new ImageScan([
            ...ImageScans::columns(DemoImageScan::result("{$image->reference}:{$image->tag}@{$image->digest}")),
            'image_id' => $image->id,
            'digest' => $image->digest,
            'customer_id' => $image->customer_id,
            'website_id' => $websiteId,
            'trigger' => $trigger,
            'started_at' => $at->copy()->subMinutes(4),
            'scanned_at' => $at,
        ]);
        $scan->created_at = $at;
        $scan->updated_at = $at;
        $scan->save();
    }
}
