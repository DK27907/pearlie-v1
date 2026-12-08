<?php

namespace Database\Factories;

use App\Models\Hospital;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $amount = fake()->randomFloat(2, 50, 50000);

        return [
            'hospital_id' => Hospital::factory(),
            'invoice_number' => fake()->unique()->bothify('INV-########'),
            'amount' => $amount,
            'status' => Invoice::STATUS_UNPAID,
            'due_date' => today()->addDays(14),
            'line_items' => [
                ['description' => 'Subscription fee', 'amount' => number_format($amount, 2, '.', '')],
            ],
        ];
    }
}
