<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryReports
{
    public function run(string $report, string $product, string $warehouse, int $limit): array
    {
        $location = null;
        if ($warehouse !== '') {
            $matches = DB::table('warehouses')->where('code', $warehouse)->orWhere('name', $warehouse)
                ->limit(2)->get(['id', 'name', 'code']);
            if ($matches->count() !== 1) {
                throw ValidationException::withMessages(['question' => $matches->isEmpty()
                    ? 'No warehouse matched that name or code. Check the warehouse code and try again.'
                    : 'More than one warehouse matched. Use its unique warehouse code.']);
            }
            $location = $matches->first();
        }

        if ($report === 'movements') {
            $query = DB::table('stock_movements as m')->join('products as p', 'p.id', '=', 'm.product_id')
                ->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
                ->when($location, fn ($q) => $q->where('m.warehouse_id', $location->id));
            $this->filterProduct($query, $product);
            $query->select('m.created_at', 'p.sku', 'w.code', 'm.type', 'm.stock_before', 'm.stock_after')
                ->orderByDesc('m.created_at')->orderByDesc('m.id');

            return $this->rows('Recent stock movements', ['Recorded at', 'SKU', 'Warehouse', 'Movement', 'Before', 'After'],
                $query, $limit, 'Recorded warehouse movements, newest first.');
        }

        $query = DB::table('products as p');
        $source = 'p';
        $scope = 'Product quantities from the catalog used at checkout.';
        if ($location) {
            $query->join('stocks as s', 's.product_id', '=', 'p.id')->where('s.warehouse_id', $location->id);
            $source = 's';
            $scope = "Recorded stock balances for {$location->name} ({$location->code}).";
        }
        $this->filterProduct($query, $product);
        $quantity = "$source.quantity";
        $minimum = "$source.minimum_stock";

        if ($report === 'overview') {
            $totals = $query->selectRaw("COUNT(*) AS products, COALESCE(SUM($quantity), 0) AS units,
                COUNT(CASE WHEN $quantity <= $minimum THEN 1 END) AS low_stock,
                COUNT(CASE WHEN $quantity <= 0 THEN 1 END) AS out_of_stock")->first();

            return ['title' => 'Stock overview', 'columns' => ['Products', 'Units', 'At or below minimum', 'Out of stock'],
                'rows' => [array_map('intval', array_values((array) $totals))], 'note' => $scope];
        }

        $query->select('p.sku', 'p.name', "$quantity as on_hand", "$minimum as minimum");
        $columns = ['SKU', 'Product', 'On hand', 'Minimum'];
        $title = 'Product stock';
        if ($report === 'reorder') {
            $query->whereColumn($quantity, '<=', $minimum)
                ->selectRaw("($minimum - $quantity) AS shortfall")->orderByDesc('shortfall');
            $title = 'Products to reorder';
            $columns[] = 'Units below minimum';
        } elseif ($report === 'out_of_stock') {
            $query->where($quantity, '<=', 0);
            $title = 'Out-of-stock products';
        }

        return $this->rows($title, $columns, $query->orderBy('p.sku'), $limit, $scope);
    }

    private function filterProduct(Builder $query, string $product): void
    {
        if ($product === '') {
            return;
        }
        $term = '%'.strtr(mb_strtolower($product), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $query->where(function (Builder $where) use ($term) {
            $where->whereRaw("LOWER(p.name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(p.sku) LIKE ? ESCAPE '!'", [$term]);
        });
    }

    private function rows(string $title, array $columns, Builder $query, int $limit, string $scope): array
    {
        $records = $query->limit($limit + 1)->get();
        $rows = $records->take($limit)->map(fn ($row) => array_values((array) $row))->values()->all();
        $note = $records->count() > $limit ? "$scope Showing the first $limit matches." : $scope;

        return compact('title', 'columns', 'rows', 'note');
    }
}
