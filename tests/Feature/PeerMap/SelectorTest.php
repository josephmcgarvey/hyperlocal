<?php

use App\Enums\SelectorType;
use App\Models\Device;
use App\Models\Group;
use App\Models\Network;
use App\Models\Tag;
use App\Rules\AclSelector;
use App\Support\Acl\Selector;
use Illuminate\Support\Facades\Validator;

it('parses each selector form', function (string $raw, SelectorType $type, ?string $value) {
    $selector = Selector::parse($raw);

    expect($selector->type)->toBe($type)
        ->and($selector->value)->toBe($value)
        ->and((string) $selector)->toBe($raw);
})->with([
    ['*', SelectorType::Any, null],
    ['tag:servers', SelectorType::Tag, 'servers'],
    ['group:engineering', SelectorType::Group, 'engineering'],
    ['device:01jzzzzzzzzzzzzzzzzzzzzzzz', SelectorType::Device, '01jzzzzzzzzzzzzzzzzzzzzzzz'],
]);

it('rejects malformed selectors', function (string $raw) {
    expect(fn () => Selector::parse($raw))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'bare word' => ['servers'],
    'unknown prefix' => ['role:admin'],
    'missing value' => ['tag:'],
    'whitespace only' => ['   '],
]);

it('treats a prefixed wildcard as a value, not a wildcard', function () {
    // "tag:*" is a tag literally named "*", which resolves to nothing —
    // it must not silently become a match-everything selector.
    $selector = Selector::parse('tag:*');

    expect($selector->type)->toBe(SelectorType::Tag)
        ->and($selector->value)->toBe('*');
});

it('accepts a selector that resolves in the network', function (string $raw) {
    $network = Network::factory()->create();
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'servers']);
    Group::factory()->create(['network_id' => $network->id, 'slug' => 'engineering']);

    $validator = Validator::make(
        ['selector' => $raw],
        ['selector' => new AclSelector($network->id)],
    );

    expect($validator->passes())->toBeTrue();
})->with(['*', 'tag:servers', 'group:engineering']);

it('rejects a selector naming something that does not exist', function () {
    $network = Network::factory()->create();
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'servers']);

    // A plausible typo: syntactically perfect, matches nothing, and would
    // otherwise read as a working rule that grants no access.
    $validator = Validator::make(
        ['selector' => 'tag:severs'],
        ['selector' => new AclSelector($network->id)],
    );

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('selector'))->toContain('does not match anything');
});

it('rejects a tag belonging to a different network', function () {
    $network = Network::factory()->create();
    $other = Network::factory()->create();
    Tag::factory()->create(['network_id' => $other->id, 'slug' => 'servers']);

    $validator = Validator::make(
        ['selector' => 'tag:servers'],
        ['selector' => new AclSelector($network->id)],
    );

    expect($validator->fails())->toBeTrue();
});

it('rejects a device from a different network', function () {
    $network = Network::factory()->create();
    $foreign = Device::factory()->create();

    $validator = Validator::make(
        ['selector' => "device:{$foreign->id}"],
        ['selector' => new AclSelector($network->id)],
    );

    expect($validator->fails())->toBeTrue();
});

it('checks syntax only when no network is given', function () {
    $passes = Validator::make(['selector' => 'tag:anything'], ['selector' => new AclSelector])->passes();
    $fails = Validator::make(['selector' => 'nonsense'], ['selector' => new AclSelector])->fails();

    expect($passes)->toBeTrue()->and($fails)->toBeTrue();
});
