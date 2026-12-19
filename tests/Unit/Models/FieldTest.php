<?php

declare(strict_types=1);

use Laraplate\Core\Models\Field;

it('field model has correct structure', function (): void {
    $reflection = new ReflectionClass(Field::class);
    $source = file_get_contents($reflection->getFileName());

    // Test fillable attributes
    expect($source)->toContain('protected $fillable');
});

it('field model uses correct traits', function (): void {
    $traits = array_values(class_uses_recursive(Field::class));

    expect($traits)->toContain(Illuminate\Database\Eloquent\Factories\HasFactory::class);
    expect($traits)->toContain(Laraplate\Core\Models\Concerns\HasActivation::class);
    expect($traits)->toContain(Laraplate\Core\Models\Concerns\HasValidations::class);
    expect($traits)->toContain(Laraplate\Core\Models\Concerns\HasVersions::class);
    expect($traits)->toContain(Laraplate\Core\SoftDeletes\SoftDeletes::class);
});

it('field model has required methods', function (): void {
    $reflection = new ReflectionClass(Field::class);

    expect($reflection->hasMethod('presets'))->toBeTrue();
    expect($reflection->hasMethod('getRules'))->toBeTrue();
    expect($reflection->hasMethod('toArray'))->toBeTrue();
});

it('field model has correct relationships', function (): void {
    $reflection = new ReflectionClass(Field::class);

    // Test presets relationship
    $method = $reflection->getMethod('presets');
    expect($method->getReturnType()->getName())->toBe(Illuminate\Database\Eloquent\Relations\BelongsToMany::class);
});

it('field model has correct method signatures', function (): void {
    $reflection = new ReflectionClass(Field::class);

    // Test getRules method
    $method = $reflection->getMethod('getRules');
    expect($method->getReturnType()->getName())->toBe('array');

    // Test toArray method
    $method = $reflection->getMethod('toArray');
    expect($method->getReturnType()->getName())->toBe('array');
});
