<?php

/*
 * Arabic validation messages. Only the rules the app actually uses are
 * translated here; add a rule's message when a form starts using that rule.
 * Anything missing falls back to Laravel's English message.
 */
return [

    'array' => 'حقل :attribute غير صالح.',
    'boolean' => 'حقل :attribute غير صالح.',
    'decimal' => 'حقل :attribute يجب أن يكون رقماً بخانتين عشريتين على الأكثر.',
    'digits_between' => 'حقل :attribute يجب أن يكون من :min إلى :max رقماً.',
    'exists' => 'القيمة المختارة في :attribute غير موجودة.',
    'max' => [
        'numeric' => 'حقل :attribute يجب ألا يزيد عن :max.',
        'string' => 'حقل :attribute يجب ألا يزيد عن :max حرفاً.',
    ],
    'min' => [
        'array' => 'اختر واحداً على الأقل في :attribute.',
        'numeric' => 'حقل :attribute يجب ألا يقل عن :min.',
        'string' => 'حقل :attribute يجب ألا يقل عن :min أحرف.',
    ],
    'password' => [
        'letters' => ':attribute يجب أن تحتوي حرفاً واحداً على الأقل.',
        'numbers' => ':attribute يجب أن تحتوي رقماً واحداً على الأقل.',
    ],
    'required' => 'حقل :attribute مطلوب.',
    'string' => 'حقل :attribute يجب أن يكون نصاً.',
    'unique' => ':attribute مستخدم من قبل.',

    'attributes' => [
        'name' => 'الاسم',
        'phone' => 'رقم الجوال',
        'password' => 'كلمة المرور',
        'roles' => 'الأدوار',
        'max_discount_percent' => 'أقصى خصم',
        'is_active' => 'حالة الحساب',
    ],

];
