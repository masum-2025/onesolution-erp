<?php

// Rule labels, key = part after "library.".
return [
    'loan_days' => ['label' => 'Days a book is lent', 'description' => 'How many days a student or other member keeps a book before it is due back.'],
    'loan_days_staff' => ['label' => 'Days a book is lent to staff', 'description' => 'How many days a teacher or staff member keeps a book.'],
    'max_books_per_member' => ['label' => 'Books a member may hold', 'description' => 'The most books a student or other member may have out at once.'],
    'max_books_staff' => ['label' => 'Books staff may hold', 'description' => 'The most books a teacher or staff member may have out at once.'],
    'max_renewals' => ['label' => 'Renewals', 'description' => 'How many times a loan may be renewed before the book must come back. 0: never.'],
    'block_when_overdue' => ['label' => 'No new book while one is late', 'description' => 'A member with a late book gets no new book until it is back.'],
    'fine_per_day' => ['label' => 'Fine for each late day', 'description' => 'Charged when a late book comes back. Empty: no fine.'],
    'fine_cap' => ['label' => 'Highest fine for one book', 'description' => 'A late fine never goes above this. Empty: no limit.'],
    'lost_book_charge' => ['label' => 'Charge for a lost book', 'description' => 'Its price (from the book), or nothing.'],
    'bill_fines_to_fees' => ['label' => 'Put student fines on the fee bill', 'description' => 'With Student fees on, a student\'s fine goes on a fee bill and is paid at the fee counter. Otherwise it is taken at the library desk.'],
    'fee_head_code' => ['label' => 'Fee head for library fines', 'description' => 'The code of the fee head fines are billed under. Made by itself the first time.'],
    'overdue_reminders' => ['label' => 'Late book reminders', 'description' => 'A mail (and an SMS where SMS is on) the day after a book was due, then once a week until it is back.'],
    'image_max_kb' => ['label' => 'Largest cover picture (KB)', 'description' => 'The largest JPG, PNG or WebP cover picture.'],
    'ebook_max_kb' => ['label' => 'Largest e-book (KB)', 'description' => 'The largest PDF or EPUB file.'],
    'categories' => [
        'loans' => 'Lending',
        'fines' => 'Fines',
        'reminders' => 'Reminders',
        'files' => 'Files',
    ],
];
