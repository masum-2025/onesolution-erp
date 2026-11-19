<?php

/*
| The kinds of defect a company starts with (it adds, renames and switches
| off its own). Names in English and Bangla; other languages are added by
| the company. applies_to: sewing (the floor), incoming (material coming in)
| or all.
*/

return [
    ['code' => 'SKIP', 'applies_to' => 'sewing', 'name' => ['en' => 'Skip stitch', 'bn' => 'সেলাই বাদ পড়া']],
    ['code' => 'BROKEN', 'applies_to' => 'sewing', 'name' => ['en' => 'Broken stitch', 'bn' => 'সেলাই ছেঁড়া']],
    ['code' => 'OPEN', 'applies_to' => 'sewing', 'name' => ['en' => 'Open seam', 'bn' => 'সেলাই খোলা']],
    ['code' => 'SPOT', 'applies_to' => 'all', 'name' => ['en' => 'Oil or dirty spot', 'bn' => 'তেল বা ময়লার দাগ']],
    ['code' => 'MEASURE', 'applies_to' => 'sewing', 'name' => ['en' => 'Out of measurement', 'bn' => 'মাপে ভুল']],
    ['code' => 'HOLE', 'applies_to' => 'incoming', 'name' => ['en' => 'Hole', 'bn' => 'ফুটো']],
    ['code' => 'SLUB', 'applies_to' => 'incoming', 'name' => ['en' => 'Slub or thick yarn', 'bn' => 'মোটা সুতা (স্লাব)']],
    ['code' => 'YARN', 'applies_to' => 'incoming', 'name' => ['en' => 'Missing or broken yarn', 'bn' => 'সুতা বাদ বা ছেঁড়া']],
    ['code' => 'SHADE', 'applies_to' => 'incoming', 'name' => ['en' => 'Shade difference', 'bn' => 'রঙের তারতম্য']],
    ['code' => 'BARRE', 'applies_to' => 'incoming', 'name' => ['en' => 'Barre or stripes', 'bn' => 'আড়াআড়ি দাগ (বারে)']],
    ['code' => 'CREASE', 'applies_to' => 'incoming', 'name' => ['en' => 'Crease mark', 'bn' => 'ভাঁজের দাগ']],
];
