<?php

declare(strict_types=1);

namespace Igniter\Api\Classes;

use Igniter\Cart\Cart;
use Igniter\Cart\Classes\CartManager;
use Igniter\Cart\Models\CartSettings;
use Igniter\Cart\Models\Menu;
use Illuminate\Support\Facades\App;

/**
 * Applies the storefront checkout's per-item rules (availability, minimum quantity,
 * stock, location, option rules and free option quantities) to an API cart.
 * Order-level checks such as opening hours and delivery coverage are left out.
 */
class OrderCartManager extends CartManager
{
    /**
     * Cart conditions are loaded by the caller, so the parent constructor is not used.
     */
    public function __construct(?Cart $cart = null)
    {
        $this->cart = $cart ?? App::make('cart');
        $this->location = App::make('location');
        $this->settings = CartSettings::instance();
    }

    /**
     * @param  array<int|string, array{option_values: array<int|string, mixed>}>  $selectedOptions  keyed by menu_option_id
     * @return array<int, array<string, mixed>>
     */
    public function prepareMenuOptions(Menu $menu, array $selectedOptions): array
    {
        return array_values($this->prepareCartMenuItemOptions($menu->menu_options, $selectedOptions));
    }
}
