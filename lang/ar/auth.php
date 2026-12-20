<?php

return [
    // One generic message for wrong phone OR wrong password — never
    // reveal which one failed (anti-enumeration).
    'invalid_credentials' => 'رقم الهاتف أو كلمة المرور غير صحيحة.',
    'account_suspended' => 'حسابك موقوف. تواصل مع الإدارة.',
    'account_pending_activation' => 'حسابك بانتظار تأكيد مدير النظام. سنعلمك برسالة عند تأكيده، ثم يمكنك تسجيل الدخول.',
    'account_not_active' => 'هذا الحساب غير مفعّل.',
    'phone_required' => 'رقم الهاتف مطلوب.',
    'password_required' => 'كلمة المرور مطلوبة.',
    'phone_already_registered' => 'رقم الهاتف مسجل مسبقاً في النظام، لا يمكنك إنشاء حساب جديد به. سجّل الدخول أو استخدم رقماً آخر.',
    'identity_already_registered' => 'رقم الهوية مسجل مسبقاً في النظام، لا يمكنك إنشاء حساب جديد به. تحقق من الرقم أو سجّل الدخول.',
    'phone_code_wrong' => 'رمز التحقق غير صحيح، تحقق من الرمز المدخل وحاول مجدداً.',
    'phone_code_expired' => 'انتهت صلاحية رمز التحقق، اطلب رمزاً جديداً ثم أدخله.',
    'phone_code_locked' => 'تجاوزت عدد محاولات إدخال الرمز المسموح، اطلب رمزاً جديداً ثم حاول مجدداً.',
    'phone_not_verified' => 'لم يتم تأكيد رقم الهاتف بعد، اطلب رمز التحقق وأدخله ثم أكمل إنشاء الحساب.',
    'address_invalid' => 'المدينة أو المديرية المختارة غير صحيحة، اخترهما من جديد ثم أكمل إنشاء الحساب.',
    'identity_image_upload_failed' => 'تعذر حفظ صورة الهوية، تحقق من الصورة والاتصال ثم حاول مجدداً.',
    'identity_image_too_large' => 'صورة الهوية كبيرة جداً، اختر صورة أصغر وحاول مجدداً.',
    'phone_code_resend_too_soon' => 'انتظر قليلاً قبل طلب رمز جديد.',
    'phone_code_sent' => 'تم حفظ رمز التحقق، وسيصلك برسالة نصية.',
];
