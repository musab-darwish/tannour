<?php

/*
 * Arabic validation messages. Only the rules the app actually uses are
 * translated here; add a rule's message when a form starts using that rule.
 * Anything missing falls back to Laravel's English message.
 */
return [

    'required' => 'حقل :attribute مطلوب.',
    'string' => 'حقل :attribute يجب أن يكون نصاً.',

    'attributes' => [
        'name' => 'الاسم',
        'phone' => 'رقم الجوال',
        'password' => 'كلمة المرور',
    ],

];
