<?php

/*
 * Arabic validation messages. Only the rules the app actually uses are
 * translated here; add a rule's message when a form starts using that rule.
 * Anything missing falls back to Laravel's English message.
 */
return [

    'after' => ':attribute يجب أن يكون بعد اليوم.',
    'array' => 'حقل :attribute غير صالح.',
    'boolean' => 'حقل :attribute غير صالح.',
    'confirmed' => 'تأكيد :attribute غير مطابق.',
    'current_password' => 'كلمة المرور الحالية غير صحيحة.',
    'date_format' => 'صيغة :attribute غير صحيحة.',
    'decimal' => 'حقل :attribute يجب أن يكون رقماً بخانتين عشريتين على الأكثر.',
    'different' => ':attribute يجب أن تختلف عن الحالية.',
    'digits_between' => 'حقل :attribute يجب أن يكون من :min إلى :max رقماً.',
    'enum' => 'القيمة المختارة في :attribute غير صالحة.',
    'exists' => 'القيمة المختارة في :attribute غير موجودة.',
    'gt' => [
        'dimensions' => 'أبعاد :attribute كبيرة جداً.',
        'numeric' => ':attribute يجب أن يكون أكبر من :value.',
    ],
    'image' => ':attribute يجب أن يكون صورة.',
    'in' => 'القيمة المختارة في :attribute غير صالحة.',
    'max' => [
        'file' => 'حجم :attribute يجب ألا يزيد عن :max كيلوبايت.',
        'numeric' => 'حقل :attribute يجب ألا يزيد عن :max.',
        'file' => ':attribute يجب أن يكون ملفاً.',
        'string' => 'حقل :attribute يجب ألا يزيد عن :max حرفاً.',
    ],
    'mimes' => ':attribute يجب أن يكون بصيغة: :values.',
    'min' => [
        'array' => 'اختر واحداً على الأقل في :attribute.',
        'numeric' => 'حقل :attribute يجب ألا يقل عن :min.',
        'string' => 'حقل :attribute يجب ألا يقل عن :min أحرف.',
    ],
    'numeric' => ':attribute يجب أن يكون رقماً.',
    'not_in' => ':attribute مستخدم لدور جاهز. اختر اسماً آخر.',
    'password' => [
        'letters' => ':attribute يجب أن تحتوي حرفاً واحداً على الأقل.',
        'numbers' => ':attribute يجب أن تحتوي رقماً واحداً على الأقل.',
    ],
    'regex' => 'صيغة :attribute غير صحيحة.',
    'required' => 'حقل :attribute مطلوب.',
    'string' => 'حقل :attribute يجب أن يكون نصاً.',
    'uploaded' => 'تعذّر رفع :attribute.',
    'unique' => ':attribute مستخدم من قبل.',

    'attributes' => [
        'proof' => 'الصورة',
        'name' => 'الاسم',
        'username' => 'اسم المستخدم',
        'phone' => 'رقم الجوال',
        'password' => 'كلمة المرور',
        'current_password' => 'كلمة المرور الحالية',
        'roles' => 'الأدوار',
        'permissions' => 'الصلاحيات',
        'max_discount_percent' => 'أقصى خصم',
        'is_active' => 'حالة الحساب',
        'value' => 'السعر',
        'startDate' => 'التاريخ',
        'startMode' => 'بدء العمل',
        'note' => 'السبب',
        'logo' => 'الشعار',
        'type' => 'النوع',
        'contact_person' => 'الشخص المسؤول',
        'address' => 'العنوان',
        'notes' => 'الملاحظات',
        'files' => ['0' => 'الملف'],
    ],

];
