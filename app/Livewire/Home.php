<?php

namespace App\Livewire;

use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Temporary home page: a living preview of the visual identity
 * (colors, fonts, buttons, status badges) until real screens replace it.
 */
#[Title('دليل الهوية')]
class Home extends Component
{
    use ShowsToasts;

    /**
     * Quick-weight buttons, in kilograms. Kept as strings: weights never pass through floats.
     *
     * @var list<string>
     */
    public const array WEIGHTS = ['1', '1.5', '2', '3'];

    public string $selectedWeight = '1';

    public function selectWeight(string $weight): void
    {
        // The value comes from the browser, so only accept one of the known weights.
        if (in_array($weight, self::WEIGHTS, true)) {
            $this->selectedWeight = $weight;
        }
    }

    /**
     * Demonstrates a toast sent from the server after an action.
     */
    public function saveDemo(): void
    {
        $this->toast("حُفظ الوزن {$this->selectedWeight} كغ.");
    }

    /**
     * Demonstrates an action behind a confirmation dialog.
     */
    public function cancelDemo(): void
    {
        $this->toast('أُلغيت الفاتورة التجريبية.', ToastType::Warning);
    }

    public function render(): View
    {
        return view('livewire.home', [
            'weights' => self::WEIGHTS,
            'palette' => $this->palette(),
        ]);
    }

    /**
     * @return list<array{token: string, hex: string, usage: string, swatch: string}>
     */
    private function palette(): array
    {
        return [
            ['token' => 'crust', 'hex' => '#8B4A1F', 'usage' => 'الرئيسي', 'swatch' => 'bg-crust'],
            ['token' => 'crust-hover', 'hex' => '#6E3815', 'usage' => 'تمرير الزر', 'swatch' => 'bg-crust-hover'],
            ['token' => 'wheat', 'hex' => '#E3A83B', 'usage' => 'الثانوي', 'swatch' => 'bg-wheat'],
            ['token' => 'wheat-soft', 'hex' => '#F6E3BC', 'usage' => 'إبراز خفيف', 'swatch' => 'bg-wheat-soft'],
            ['token' => 'dough', 'hex' => '#FBF6EC', 'usage' => 'خلفية الصفحات', 'swatch' => 'bg-dough'],
            ['token' => 'surface', 'hex' => '#FFFFFF', 'usage' => 'البطاقات', 'swatch' => 'bg-surface'],
            ['token' => 'line', 'hex' => '#E8DCC8', 'usage' => 'الحدود', 'swatch' => 'bg-line'],
            ['token' => 'ink', 'hex' => '#2B1D12', 'usage' => 'النص', 'swatch' => 'bg-ink'],
            ['token' => 'ink-muted', 'hex' => '#6B5848', 'usage' => 'نص ثانوي', 'swatch' => 'bg-ink-muted'],
            ['token' => 'success', 'hex' => '#2F855A', 'usage' => 'مدفوع، مؤكد', 'swatch' => 'bg-success'],
            ['token' => 'warning', 'hex' => '#C77D0A', 'usage' => 'بانتظار التأكيد', 'swatch' => 'bg-warning'],
            ['token' => 'danger', 'hex' => '#C0392B', 'usage' => 'عجز، ملغى', 'swatch' => 'bg-danger'],
        ];
    }
}
