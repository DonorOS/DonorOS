<?php

declare(strict_types=1);

use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\Tag;

it('labels constituents, households, and gifts', function () {
    $tag = Tag::factory()->create();
    $constituent = Constituent::factory()->create();
    $household = Household::factory()->create();
    $gift = Gift::factory()->create();

    $constituent->tags()->attach($tag);
    $household->tags()->attach($tag);
    $gift->tags()->attach($tag);

    expect($tag->constituents()->pluck('constituents.id')->all())->toBe([$constituent->id])
        ->and($tag->households()->pluck('households.id')->all())->toBe([$household->id])
        ->and($tag->gifts()->pluck('gifts.id')->all())->toBe([$gift->id]);
});

it('stores the kind of record under a short name, not a class name', function () {
    $tag = Tag::factory()->create();
    $constituent = Constituent::factory()->create();

    $constituent->tags()->attach($tag);

    $this->assertDatabaseHas('taggables', [
        'tag_id' => $tag->id,
        'taggable_type' => 'constituent',
        'taggable_id' => $constituent->id,
    ]);
});
