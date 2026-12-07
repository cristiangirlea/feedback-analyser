<?php

return [

    // Every list is paged; a client may ask for fewer or more rows, up to the maximum.
    'default_page_size' => (int) env('LIST_DEFAULT_PAGE_SIZE', 50),

    'max_page_size' => (int) env('LIST_MAX_PAGE_SIZE', 200),

];
