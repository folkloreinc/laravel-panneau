<?php

namespace Panneau\Tests\Unit\Fields;

use InvalidArgumentException;
use LogicException;
use Panneau\Fields\Image;
use Panneau\Fields\Media;
use Panneau\Tests\TestCase;

class ImageTest extends TestCase
{
    public function test_an_image_field_is_a_media_field_for_images(): void
    {
        $field = Image::make('cover');

        $this->assertInstanceOf(Media::class, $field);
        $this->assertSame([
            'name' => 'cover',
            'type' => 'image',
            'rules' => [['rule' => 'accept', 'value' => ['image/*']]],
            'accept' => ['image/*'],
        ], $field->toDefinition());
        $this->assertTrue($field->hasAccept());
        $this->assertSame(['image/png'], Image::make('cover')->accept('image/png')->toDefinition()['accept']);
        $this->assertSame([['rule' => 'accept', 'value' => ['image/png']]], Image::make('cover')->accept('image/png')->toDefinition()['rules']);
    }

    public function test_the_options_of_the_editor(): void
    {
        $this->assertSame([
            'name' => 'cover',
            'type' => 'image',
            'rules' => [['rule' => 'accept', 'value' => ['image/*']]],
            'multiple' => true,
            'accept' => ['image/*'],
            'resource' => ['images', 'photos'],
            'ratios' => ['16:9', '1:1'],
            'rotate' => false,
            'focalPoint' => true,
            'transformBase' => 'original',
        ], Image::make('cover')
            ->resource('images', 'photos')
            ->multiple()
            ->ratios(['16:9', '1:1', '16:9'])
            ->rotate(false)
            ->focalPoint()
            ->transformBase('original')
            ->toDefinition());
    }

    public function test_the_crop_rule(): void
    {
        $this->assertSame(
            [['rule' => 'crop', 'value' => ['ratios' => ['16:9', '1:1'], 'required' => true], 'message' => 'Crop it.']],
            Media::make('cover')->crop(['16:9', '1:1'], required: true, message: 'Crop it.')->toDefinition()['rules'],
        );
        $this->assertSame([['rule' => 'crop', 'value' => ['required' => true]]], Media::make('cover')->crop(required: true)->toDefinition()['rules']);
    }

    public function test_an_invalid_ratio_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Image::make('cover')->ratios(['16/9']);
    }

    public function test_an_invalid_ratio_of_the_crop_rule_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Image::make('cover')->crop(['0:1']);
    }

    public function test_an_invalid_transform_base_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Image::make('cover')->transformBase('library');
    }

    public function test_a_field_that_keeps_ids_has_no_crop_rule(): void
    {
        $this->expectException(LogicException::class);
        Media::make('cover')->transforms(false)->crop(required: true);
    }

    public function test_a_field_without_transforms_says_it_and_has_no_editor(): void
    {
        $this->assertSame([
            'name' => 'cover',
            'type' => 'image',
            'rules' => [['rule' => 'accept', 'value' => ['image/*']]],
            'accept' => ['image/*'],
            'resource' => 'images',
            'transforms' => false,
        ], Image::make('cover')
            ->resource('images')
            ->rotate(false)
            ->focalPoint()
            ->transformBase('original')
            ->ratios([])
            ->transforms(false)
            ->toDefinition());
        $this->assertSame(false, Media::make('file')->transforms(false)->toDefinition()['transforms']);
        $this->assertArrayNotHasKey('transforms', Media::make('file')->transforms()->toDefinition());
        $this->assertArrayNotHasKey('transforms', Image::make('cover')->toDefinition());
        // Back on, the editor's options are back
        $this->assertSame(['16:9'], Image::make('cover')->transforms(false)->transforms()->ratios(['16:9'])->toDefinition()['ratios']);
    }

    public function test_a_field_without_transforms_has_no_ratios(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The image field "cover" keeps no transform (transforms(false)), so it has no editor to suggest ratios.');
        Image::make('cover')->transforms(false)->ratios(['16:9']);
    }

    public function test_ratios_refuse_a_field_without_transforms_after_them(): void
    {
        $this->expectException(LogicException::class);
        Image::make('cover')->ratios(['16:9'])->transforms(false);
    }

    public function test_an_image_field_without_transforms_has_no_crop_rule(): void
    {
        $this->expectException(LogicException::class);
        Image::make('cover')->crop(required: true)->transforms(false);
    }

    public function test_fields_keep_transforms_by_default(): void
    {
        $this->assertTrue(config('panneau.media.transforms'));
        $this->assertTrue(Image::make('cover')->keepsTransforms());
        $this->assertSame(['16:9'], Image::make('cover')->ratios(['16:9'])->toDefinition()['ratios']);
    }

    public function test_fields_without_transforms_by_default_have_no_editor(): void
    {
        config()->set('panneau.media.transforms', false);

        $field = Image::make('cover')
            ->resource('images', 'photos')
            ->ratios(['16:9'])
            ->rotate(false)
            ->crop(['1200:630'], required: true);

        $this->assertFalse($field->keepsTransforms());
        $this->assertSame([
            'name' => 'cover',
            'type' => 'image',
            'rules' => [['rule' => 'accept', 'value' => ['image/*']]],
            'accept' => ['image/*'],
            'resource' => ['images', 'photos'],
            'transforms' => false,
        ], $field->toDefinition());
        // Without another rule, no rules at all
        $this->assertSame(['name' => 'gallery', 'type' => 'media', 'transforms' => false], Media::make('gallery')->crop(['16:9'], required: true)->toDefinition());
        // The values keep their shape, without the transform
        $this->assertSame(['id' => 'med_1', 'resource' => 'photos'], $field->serialize(['id' => 'med_1', 'resource' => 'photos', 'transform' => ['rotate' => 90]]));
    }

    public function test_a_field_s_own_transforms_win_over_the_default(): void
    {
        config()->set('panneau.media.transforms', false);

        $field = Image::make('share')->transforms()->ratios(['16:9'])->crop(['1200:630'], required: true);
        $this->assertTrue($field->keepsTransforms());
        $this->assertSame(['16:9'], $field->toDefinition()['ratios']);
        $this->assertArrayNotHasKey('transforms', $field->toDefinition());
        $this->assertContains(['rule' => 'crop', 'value' => ['ratios' => ['1200:630'], 'required' => true]], $field->toDefinition()['rules']);

        config()->set('panneau.media.transforms', true);
        $this->assertSame(false, Media::make('file')->transforms(false)->toDefinition()['transforms']);
    }

    public function test_a_field_s_own_transforms_false_still_refuses_a_crop_rule(): void
    {
        config()->set('panneau.media.transforms', false);

        $this->expectException(LogicException::class);
        Image::make('cover')->crop(required: true)->transforms(false);
    }
}
