<?php

namespace App\Jobs;

use App\Models\Product;
use App\Support\ProductName;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UpdateOrCreateProductJob
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $productData;
    protected $itemLocations;
    protected $rowCount;

    public function __construct(array $productData, $itemLocations = null, $rowCount = null)
    {
        $this->productData = $productData;
        $this->itemLocations = $itemLocations;
        $this->rowCount = $rowCount;
    }

    public function handle()
    {
        $data = $this->productData;
        $data['name'] = trim(preg_replace('/\s+/', ' ', (string) ($data['name'] ?? ''))); // CL-116: no stray spaces in names
        $c = (int) $data['company_id'];
        try {
            $existing = Product::where('name', $data['name'])->where('company_id', $c)->first();
            if ($existing) {
                // [CL-031] an import never changes an existing item's cost or price.
                // [CL-116] nor its item code (the ERP keys on it; codes never change), its company or its creator.
                unset($data['cost'], $data['srp'], $data['code'], $data['company_id'], $data['created_by']);
                // a barcode or SKU already used by ANOTHER item is not copied over
                foreach (['barcode', 'sku'] as $f) {
                    if (!empty($data[$f]) && DB::table('products')->where('company_id', $c)->where($f, $data[$f])->where('id', '<>', $existing->id)->exists()) {
                        self::report($c, $data['name'], 'updated', "$f {$data[$f]} not changed: already used by another item");
                        unset($data[$f]);
                    }
                }
                $existing->update($data);
                $product = $existing;
                self::report($c, $data['name'], 'updated', null);
            } else {
                // [CL-116] the same checks as adding an item by hand (CL-093): no near-copies, no duplicate barcode or SKU
                if ($same = ProductName::sameAs($c, $data['name'])) {
                    return self::report($c, $data['name'], 'skipped', 'same item as "' . $same->name . '" (code ' . $same->code . ')');
                }
                foreach (['barcode', 'sku'] as $f) {
                    if (!empty($data[$f]) && ($o = DB::table('products')->where('company_id', $c)->where($f, $data[$f])->first(['code', 'name']))) {
                        return self::report($c, $data['name'], 'skipped', "$f {$data[$f]} already used by \"{$o->name}\" (code {$o->code})");
                    }
                }
                $product = Product::create($data);
                self::report($c, $data['name'], 'created', 'code ' . $product->code);
            }
            if ($this->itemLocations) {
                $product->itemLocations()->sync([$this->itemLocations]);
            }
        } catch (\Exception $e) {
            // was dd(): one bad row stopped the whole import with no record
            Log::error('Product import row failed', ['name' => $data['name'] ?? null, 'error' => $e->getMessage()]);
            self::report($c, $data['name'] ?? '', 'failed', mb_substr($e->getMessage(), 0, 250));
        }
    }

    // [CL-116] what happened to each imported row, shown on the import page
    private static function report(int $companyId, ?string $name, string $result, ?string $reason): void
    {
        DB::table('product_import_results')->insert([
            'company_id' => $companyId, 'name' => mb_substr((string) $name, 0, 255), 'result' => $result,
            'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
