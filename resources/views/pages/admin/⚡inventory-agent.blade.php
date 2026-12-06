<?php

use App\Services\GroqInventoryAgent;
use App\Services\InventoryReports;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Groq inventory agent')] class extends Component {
    public string $question = '';

    #[Locked]
    public ?array $report = null;

    #[Locked]
    public string $answeredQuestion = '';

    public function boot(): void
    {
        $admin = auth('admin')->user();
        abort_unless($admin && Gate::forUser($admin)->allows('access'), 403);
    }

    public function ask(GroqInventoryAgent $agent, InventoryReports $reports): void
    {
        $this->reset('report', 'answeredQuestion');
        $this->resetValidation();
        $this->question = trim($this->question);
        $this->validate(['question' => ['required', 'string', 'min:3', 'max:500']]);

        if (filled(config('services.groq.key'))) {
            $key = 'groq-inventory:'.auth('admin')->id();
            if (RateLimiter::increment("$key:minute", 60) > 5) {
                $this->addError('question', 'You have reached the limit of five questions per minute. Try again shortly.');
                return;
            }
            if (RateLimiter::increment("$key:day", 86400) > config('services.groq.daily_questions')) {
                $this->addError('question', 'You have reached your daily question limit. Try again later.');
                return;
            }
        }

        $this->report = $agent->ask($this->question, $reports);
        $this->answeredQuestion = $this->question;
    }
};
?>

<div>
    <h1 class="h3 fw-bold">Groq inventory agent</h1>
    <p class="text-muted">Ask about stock levels, reorder needs, or recent warehouse movements. Groq receives your question. Inventory figures are read locally.</p>

    <form wire:submit="ask" class="dashboard-card mb-4">
        <label class="form-label fw-semibold" for="inventory-question">Inventory question</label>
        <textarea id="inventory-question" wire:model="question" maxlength="500" rows="2" required
            @error('question') aria-invalid="true" aria-describedby="inventory-error" @enderror
            placeholder="Which products are furthest below their minimum stock?"
            class="form-control @error('question') is-invalid @enderror"></textarea>
        @error('question') <p id="inventory-error" class="text-danger mt-2 mb-0" role="alert">{{ $message }}</p> @enderror
        <div class="d-flex flex-wrap gap-2 my-3" aria-label="Example questions">
            @foreach (['Show stock totals', 'Which 10 products need reordering?', 'Show the latest 5 stock movements'] as $example)
                <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="$set('question', '{{ $example }}')">{{ $example }}</button>
            @endforeach
        </div>
        <button class="btn btn-primary" type="submit" wire:loading.attr="disabled" wire:target="ask">
            <span wire:loading.remove wire:target="ask">Run report</span>
            <span wire:loading wire:target="ask" role="status">Checking inventory…</span>
        </button>
        <a class="ms-2" href="{{ route('stocks.index') }}">Open stock page</a>
    </form>

    @if ($report)
        <section class="dashboard-card" aria-live="polite">
            <h2 class="h5 fw-bold">{{ $report['title'] }}</h2>
            <p class="mb-1">{{ $answeredQuestion }}</p>
            <p class="small text-muted">{{ $report['note'] }}</p>
            @if (count($report['rows']))
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead><tr>@foreach ($report['columns'] as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach ($report['rows'] as $row)
                                <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="mb-0">No matching inventory records.</p>
            @endif
        </section>
    @endif
</div>
