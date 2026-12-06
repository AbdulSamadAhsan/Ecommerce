<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GroqInventoryAgent
{
    private const REPORTS = ['overview', 'reorder', 'out_of_stock', 'product_stock', 'movements', 'unsupported'];

    public function ask(string $question, InventoryReports $reports): array
    {
        $key = config('services.groq.key');
        if (blank($key)) {
            throw ValidationException::withMessages(['question' => 'Groq is not configured. Set GROQ_API_KEY on the server or open the Stock page.']);
        }

        try {
            $response = Http::withToken($key)->acceptJson()->connectTimeout(3)->timeout(20)
                ->withoutRedirecting()->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => config('services.groq.model'),
                    'messages' => [
                        ['role' => 'system', 'content' => 'Choose one inventory report for this standalone question. Use product and warehouse filters only when supplied. Choose unsupported for writes, unrelated topics, ambiguous follow-ups or unsupported metrics.'],
                        ['role' => 'user', 'content' => $question],
                    ],
                    'tools' => [['type' => 'function', 'function' => $this->reportTool()]],
                    'tool_choice' => ['type' => 'function', 'function' => ['name' => 'inventory_report']],
                    'parallel_tool_calls' => false,
                    'temperature' => 0,
                    'max_completion_tokens' => 400,
                ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['question' => 'Could not reach Groq. Try again shortly.']);
        }

        if (! $response->successful()) {
            Log::warning('Groq inventory request failed', ['status' => $response->status()]);
            throw ValidationException::withMessages(['question' => match ($response->status()) {
                401, 403 => 'Groq rejected the server credentials or model access. Check the Groq settings.',
                429 => 'The Groq usage limit was reached. Check the account quota or try again later.',
                default => 'Groq is temporarily unavailable. Try again shortly.',
            }]);
        }

        $choice = $response->json('choices.0');
        $calls = data_get($choice, 'message.tool_calls');
        if (data_get($choice, 'finish_reason') !== 'tool_calls' || ! is_array($calls) || count($calls) !== 1
            || data_get($calls, '0.type') !== 'function' || data_get($calls, '0.function.name') !== 'inventory_report'
            || ! is_string($argumentsJson = data_get($calls, '0.function.arguments'))) {
            throw $this->invalidResponse();
        }

        $arguments = json_decode($argumentsJson, true);
        $validator = Validator::make(['args' => $arguments], [
            'args' => ['required', 'array:report,product,warehouse,limit'],
            'args.report' => ['required', 'string', Rule::in(self::REPORTS)],
            'args.product' => ['present', 'string', 'max:120'],
            'args.warehouse' => ['present', 'string', 'max:120'],
            'args.limit' => ['required', 'integer', 'between:1,25'],
        ]);

        if ($validator->fails()) {
            throw $this->invalidResponse();
        }

        if ($arguments['report'] === 'unsupported') {
            throw ValidationException::withMessages(['question' => 'Ask for current stock, products to reorder, a product lookup, or recent stock movements. Inventory changes must be made through the stock workflows.']);
        }

        return $reports->run($arguments['report'], trim($arguments['product']), trim($arguments['warehouse']), (int) $arguments['limit']);
    }

    private function invalidResponse(): ValidationException
    {
        return ValidationException::withMessages(['question' => 'Groq did not select a valid inventory report. Try a more specific question.']);
    }

    private function reportTool(): array
    {
        return [
            'name' => 'inventory_report',
            'description' => 'Display a live inventory report in the admin dashboard.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'report' => ['type' => 'string', 'enum' => self::REPORTS,
                        'description' => 'overview for totals; reorder for quantities at or below minimum; out_of_stock for zero or negative quantities; product_stock for listing or searching products; movements for recent ledger entries.'],
                    'product' => ['type' => 'string', 'description' => 'Product name or SKU search text. Empty string for all products.'],
                    'warehouse' => ['type' => 'string', 'description' => 'Exact warehouse name or code. Empty string for all warehouses.'],
                    'limit' => ['type' => 'integer', 'description' => 'Requested row count, between 1 and 25. Default 10.'],
                ],
                'required' => ['report', 'product', 'warehouse', 'limit'],
                'additionalProperties' => false,
            ],
        ];
    }
}
