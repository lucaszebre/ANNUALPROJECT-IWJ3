<?php

use App\Support\CommentContentFilter;

it('flags configured banned words without matching a larger word', function () {
    $filter = new CommentContentFilter;

    expect($filter->isFlagged('Contenu interdit ici', ['interdit']))->toBeTrue()
        ->and($filter->isFlagged('Ce mot contientinterditplus'))->toBeFalse();
});

it('flags comments containing an excessive number of links', function () {
    $filter = new CommentContentFilter;

    expect($filter->isFlagged('https://a.test www.b.test https://c.test'))->toBeTrue()
        ->and($filter->isFlagged('https://a.test et https://b.test'))->toBeFalse();
});
