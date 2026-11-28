<?php
return [
    'schema_version'=>1,
    'defaults'=>[
        'minimum_base_minutes'=>30,'school_max_minutes'=>180,'holiday_max_minutes'=>300,
        'category_one_max'=>90,'category_two_max'=>180,
        'extension_plan_minimum'=>60,'extension_short_minimum'=>30,'extension_long_minimum'=>120,
        'staff_base'=>2,'staff_child_step'=>10,'qualified_staff_minimum'=>1,'opening_minimum_minutes'=>360,
    ],
    'labels'=>[
        'minimum_base_minutes'=>'基本報酬の最低時間（分）','school_max_minutes'=>'学校日の基本支援上限（分）',
        'holiday_max_minutes'=>'休業日・児発の基本支援上限（分）','category_one_max'=>'時間区分1の上限（分）',
        'category_two_max'=>'時間区分2の上限（分）','extension_plan_minimum'=>'計画する延長の最低時間（分）',
        'extension_short_minimum'=>'利用者都合の短縮時の最低延長（分）','extension_long_minimum'=>'長時間の延長区分の下限（分）',
        'staff_base'=>'延長時の基本配置人数','staff_child_step'=>'配置を1名増やす児童数の単位',
        'qualified_staff_minimum'=>'基準職員の最低配置人数','opening_minimum_minutes'=>'運営規程の最低営業時間（分）',
    ],
];
