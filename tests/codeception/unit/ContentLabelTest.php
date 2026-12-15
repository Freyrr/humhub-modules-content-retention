<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;

/**
 * The text and the link of a content are shown only to users who may see it.
 * The administrator (user 1) is not a member of space 2.
 */
class ContentLabelTest extends RetentionTestCase
{
    private const HIDDEN = 'text hidden: you do not have access to this content';

    public function testPrivateContentIsHiddenFromAnAdministratorWhoIsNotAMember(): void
    {
        $content = $this->privatePost();

        $this->becomeUser('Admin');
        $this->assertHidden($content);

        Space::findOne(['id' => 2])->addMember(1);
        $this->assertNotNull(Membership::findOne(['space_id' => 2, 'user_id' => 1]));
        $this->assertVisible(Content::findOne(['id' => $content->id]));
    }

    public function testPublicContentIsShown(): void
    {
        $content = $this->postWith(Content::VISIBILITY_PUBLIC);

        $this->becomeUser('Admin');
        $this->assertVisible($content);
    }

    public function testPublicContentOfASpaceThatBecamePrivateIsHidden(): void
    {
        $content = $this->postWith(Content::VISIBILITY_PUBLIC);
        Space::updateAll(['visibility' => Space::VISIBILITY_NONE], ['id' => 2]);

        $this->becomeUser('Admin');
        $this->assertHidden(Content::findOne(['id' => $content->id]));
    }

    public function testPrivateContentOfAProfileIsHidden(): void
    {
        $content = $this->postWith(Content::VISIBILITY_PRIVATE, User::findOne(['id' => 3]));

        $this->becomeUser('Admin');
        $this->assertHidden($content);
    }

    public function testTheTextIsPlainText(): void
    {
        $post = $this->oldPost("**Bold** and [a link](https://example.com)\n\nSecond   line");

        $this->becomeUser('User2');
        $text = ContentLabel::text($post->content);

        $this->assertStringNotContainsString('**', $text);
        $this->assertStringNotContainsString('](', $text);
        $this->assertStringContainsString('Bold and a link', $text);
        $this->assertStringContainsString('Second line', $text);
    }

    public function testReadableTypeNames(): void
    {
        $this->assertSame('Post', ContentLabel::typeName(Post::class));
        // A type whose module is gone.
        $this->assertSame('Other', ContentLabel::typeName('humhub\modules\gone\models\Other'));
    }

    public function testDeletedRecordGetsItsTypeAndNumber(): void
    {
        $this->assertSame('Post #42', ContentLabel::text(null, Post::class, 42));
    }

    private function privatePost(): Content
    {
        return $this->postWith(Content::VISIBILITY_PRIVATE);
    }

    private function postWith(int $visibility, $container = null): Content
    {
        $post = $this->oldPost('Secret plan', $container);
        Content::updateAll(['visibility' => $visibility], ['id' => $post->content->id]);

        return Content::findOne(['id' => $post->content->id]);
    }

    private function assertVisible(Content $content): void
    {
        $this->assertStringEndsWith(': Secret plan', ContentLabel::text($content));
        $this->assertNotNull(ContentLabel::url($content));
    }

    private function assertHidden(Content $content): void
    {
        $text = ContentLabel::text($content);
        $this->assertStringContainsString(self::HIDDEN, $text);
        $this->assertStringContainsString('#' . $content->object_id, $text);
        $this->assertStringNotContainsString('Secret', $text);
        $this->assertNull(ContentLabel::url($content));
    }
}
