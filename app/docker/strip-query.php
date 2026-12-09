<?php

// Copies the development server's output line by line, every address without its query string, which can hold search words.
while (($line = fgets(STDIN)) !== false) {
    // A line the pattern cannot be applied to is dropped, never copied as it was.
    fwrite(STDOUT, preg_replace('#(/[^\s?]*)\?\S*#', '$1', $line) ?? "\n");
}
