<?php

return [
    'templates' => [
        'compliance_expiring' => [
            'subject' => '{{ organization }}-এর {{ count }}টা কারখানার অডিট নবায়ন করতে হবে',
            'body' => '{{ organization }}-এর এই অডিটগুলোর মেয়াদ শিগগির শেষ হবে বা শেষ হয়ে গেছে:

{{ audits }}

নবায়নের পরিকল্পনা করতে রেজিস্টার খুলুন।',
            'action' => 'অডিট রেজিস্টার খুলুন',
        ],
        'compliance_result_received' => [
            'subject' => '{{ other }}-এর পাঠানো অডিটের ফলাফল: {{ organization }}-এর {{ service }}',
            'body' => '{{ other }} {{ organization }}-এর {{ service }}-এর ফলাফল পাঠিয়েছে। মিলিয়ে দেখে রেজিস্টারে গ্রহণ করুন, অথবা কারণসহ প্রত্যাখ্যান করুন।',
            'action' => 'ফলাফল দেখুন',
        ],
        'compliance_quote_received' => [
            'subject' => '{{ other }}-এর কোটেশন {{ number }}',
            'body' => '{{ other }} {{ organization }}-এর জন্য {{ number }} কোটেশন পাঠিয়েছে। দেখে গ্রহণ বা প্রত্যাখ্যান করুন; তাদের আপনার উত্তর জানানো হবে।',
            'action' => 'নবায়নের তালিকা খুলুন',
        ],
        'compliance_invoice_received' => [
            'subject' => '{{ other }}-এর বিল {{ number }}',
            'body' => '{{ other }} {{ organization }}-এর জন্য {{ number }} বিল পাঠিয়েছে। দেখে নিন; হিসাব রাখলে এক চাপে খসড়া কেনার বিল হিসেবে তুলতে পারবেন।',
            'action' => 'নবায়নের তালিকা খুলুন',
        ],
        'compliance_renewal_answered' => [
            'subject' => '{{ other }} আপনার নবায়নের অনুরোধের উত্তর দিয়েছে: {{ status }}',
            'body' => '{{ organization }}-এর {{ service }} নবায়ন: {{ status }}। নির্ধারিত দিন: {{ planned }}।',
            'action' => 'নবায়নের তালিকা খুলুন',
        ],
        'compliance_advice_answered' => [
            'subject' => '{{ other }}: {{ answer }} ({{ amount }})',
            'body' => '{{ organization }}-এর জন্য {{ amount }} পরিশোধের কথা আপনি {{ other }}-কে জানিয়েছিলেন। তাঁদের উত্তর: {{ answer }}।',
            'action' => 'নবায়নের তালিকা খুলুন',
        ],
    ],
    'catalog' => [
        'compliance_expiring' => [
            'name' => 'নবায়নের অপেক্ষায় অডিট',
            'description' => 'অডিটের মেয়াদ শেষের আগে রিমাইন্ডারের দিনগুলোতে আর মেয়াদ পেরোলে, যাঁরা কমপ্লায়েন্স পরিচালনা করেন তাঁদের কাছে।',
        ],
        'compliance_result_received' => [
            'name' => 'অডিট প্রতিষ্ঠানের পাঠানো অডিটের ফলাফল',
            'description' => 'সংযুক্ত অডিট প্রতিষ্ঠান ফলাফল পাঠালে, যাঁরা ফলাফল রেজিস্টারে গ্রহণ করেন তাঁদের কাছে।',
        ],
        'compliance_quote_received' => [
            'name' => 'অডিট প্রতিষ্ঠানের কোটেশন',
            'description' => 'সংযুক্ত অডিট প্রতিষ্ঠান কোটেশন পাঠালে, যাঁরা কোটেশনের উত্তর দেন তাঁদের কাছে।',
        ],
        'compliance_invoice_received' => [
            'name' => 'অডিট প্রতিষ্ঠানের বিল',
            'description' => 'সংযুক্ত অডিট প্রতিষ্ঠান নতুন বিল পাঠালে, যাঁরা অডিট প্রতিষ্ঠানের বিল দেখেন তাঁদের কাছে।',
        ],
        'compliance_renewal_answered' => [
            'name' => 'নবায়নের অনুরোধের উত্তর',
            'description' => 'অডিট প্রতিষ্ঠান অনুরোধ গ্রহণ, প্রত্যাখ্যান বা শেষ করলে, যাঁরা নবায়নের অনুরোধ পাঠান তাঁদের কাছে।',
        ],
        'compliance_advice_answered' => [
            'name' => 'জানানো পরিশোধের উত্তর',
            'description' => 'সংযুক্ত অডিট প্রতিষ্ঠানকে যিনি পরিশোধের কথা জানিয়েছেন তাঁর কাছে, যখন অডিট প্রতিষ্ঠান সেটা হিসাবে তোলেন বা বলেন টাকা পাননি।',
        ],
    ],
    'expires_on' => ':date-এ মেয়াদ শেষ',
    'expired_on' => ':date-এ মেয়াদ শেষ হয়েছে',
];
