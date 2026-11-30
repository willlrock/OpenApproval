<?php

namespace App\Telegram;

use App\Models\Supplier;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «Похожие поставщики» step shared by the expense dialog and the supply
 * conversion: up to five matches as sup:{id} buttons plus a sup:new button that
 * keeps the typed name. What sup:new does stays with each dialog.
 */
class SupplierSuggestions
{
    /** @return Collection<int, Supplier> Active suppliers only, as on the website. */
    public static function search(string $text): Collection
    {
        return app(\App\Services\SupplierDirectory::class)->search($text, 5);
    }

    public static function keyboard(Collection $suppliers, string $keepLabel): InlineKeyboardMarkup
    {
        $keyboard = InlineKeyboardMarkup::make();
        foreach ($suppliers as $supplier) {
            $keyboard->addRow(InlineKeyboardButton::make("🏢 {$supplier->name}", callback_data: "sup:{$supplier->id}"));
        }

        return $keyboard->addRow(InlineKeyboardButton::make($keepLabel, callback_data: 'sup:new'));
    }
}
