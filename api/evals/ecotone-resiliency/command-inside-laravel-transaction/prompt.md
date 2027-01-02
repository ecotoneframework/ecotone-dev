---
description: "A Laravel controller sending a command inside DB::transaction() that has to survive a short failure"
tags: [ecotone-resiliency]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
I have a Laravel 11 app with Ecotone 2.0 (`ecotone/laravel` and `ecotone/dbal`, MySQL, no Enterprise licence). This controller places an order:

```php
<?php

namespace App\Http\Controllers;

use App\Models\CheckoutAudit;
use App\Orders\PlaceOrder;
use Ecotone\Api\Gateway\CommandBus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CheckoutController extends Controller
{
    public function __construct(private CommandBus $commandBus) {}

    public function store(Request $request)
    {
        DB::transaction(function () use ($request) {
            CheckoutAudit::create(['cart_id' => $request->input('cartId'), 'user_id' => $request->user()->id]);

            $this->commandBus->send(new PlaceOrder($request->input('cartId')));
        });

        return response()->noContent();
    }
}
```

The `PlaceOrder` handler reads the current price from our pricing service over HTTP and saves the order. A few times a day the pricing service answers with a 503 for a moment, the handler throws `PricingUnavailable`, and the customer sees an error page. A second try right after that would work.

The handler also throws `OrderRejected` for an invalid cart. That rejection must reach the controller after just one attempt.

The audit row and the order have to be saved together or not at all, and the audit row must stay in the controller, because it is also written by code that does not use Ecotone. Make the checkout survive such a short failure, up to 3 attempts in total. Show the code I have to change and explain how the attempts happen. Don't ask questions.
