<?php

namespace Database\Seeders;

use App\Enums\CustomerType;
use App\Models\Customer;
use Illuminate\Database\Seeder;

/**
 * Demo customers for local development only.
 */
class CustomerSeeder extends Seeder
{
    public function run(): void
    {
        $institutions = [
            ['جمعية الإغاثة الخيرية', '0599101010', 'أبو محمد', 'شارع الجلاء، غزة'],
            ['مركز إيواء مدرسة الفلاح', '0599202020', 'أم أحمد', 'حي الزيتون'],
            ['مطبخ الخير المجتمعي', '0599303030', null, null],
        ];

        foreach ($institutions as [$name, $phone, $contact, $address]) {
            Customer::create([
                'type' => CustomerType::Institution,
                'name' => $name,
                'phone' => $phone,
                'contact_person' => $contact,
                'address' => $address,
            ]);
        }

        foreach ([['محمد أبو سالم', '0598111222'], ['فاطمة الكحلوت', '0597333444'], ['خالد حمدان', '0569555666']] as [$name, $phone]) {
            Customer::create(['type' => CustomerType::Individual, 'name' => $name, 'phone' => $phone]);
        }
    }
}
