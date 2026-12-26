<?php

use App\Services\PageText;

test('scripts, styles and page chrome are dropped', function () {
    $html = '<html><head><title>T</title><style>p{}</style></head><body>'
        .'<header>Site menu</header><nav>Home About</nav>'
        .'<p>First   paragraph.</p><script>alert(1)</script><p>Second</p>'
        .'<footer>Copyright</footer></body></html>';

    expect(PageText::extract($html))->toBe('First paragraph. Second');
});

test('main is preferred over the rest of the body', function () {
    $html = '<body><aside>Related links</aside><main><h1>Post</h1><p>Body text.</p></main></body>';

    expect(PageText::extract($html))->toBe('Post Body text.');
});

test('long pages are cut', function () {
    $text = PageText::extract('<p>'.str_repeat('가', PageText::MAX_CHARS + 100).'</p>');

    expect(mb_strlen($text))->toBe(PageText::MAX_CHARS);
});
