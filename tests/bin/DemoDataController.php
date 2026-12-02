<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\dev;

use humhub\modules\comment\models\Comment;
use humhub\modules\content\jobs\PurgeDeletedContents;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\DailyRun;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\file\models\FileContent;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\topic\models\Topic;
use humhub\modules\user\models\Group;
use humhub\modules\user\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Demo data for the development HumHub of tests/docker-compose.yml, used by
 * the marketplace screenshots. Registered only in that container by
 * tests/bin/dev-setup.sh; never shipped with the module.
 *
 * Creates spaces, users and posts of a small organisation over the last
 * three years, runs the module for real (quarantine, hand-over to the
 * HumHub trash, deletion by HumHub, restore, trash) and adds a history of
 * daily runs for the statistics.
 */
class DemoDataController extends Controller
{
    private const DAY = 86400;

    public function actionIndex(): int
    {
        if (RetentionRun::find()->exists()) {
            $this->stdout("Demo data already present (use dev-setup.sh --reset to start over).\n");

            return ExitCode::OK;
        }
        mt_srand(42);
        /** @var Module $module */
        $module = Yii::$app->getModule('content-retention');

        $admin = User::findOne(['id' => 1]);
        $admin->profile->firstname = 'Laura';
        $admin->profile->lastname = 'Conti';
        $admin->profile->title = 'Community manager';
        $admin->profile->save();
        $marco = $this->user('marco', 'Marco', 'Rossi');
        $giulia = $this->user('giulia', 'Giulia', 'Verdi');
        $this->as($admin);

        $projects = $this->space('Projects', 'Website redesign, events and other team projects');
        $announcements = $this->space('Announcements', 'News from the office');
        $community = $this->space('Community', 'Free chat, questions and ideas');

        $policy = new Topic(['name' => 'Policy', 'contentcontainer_id' => $announcements->contentcontainer_id]);
        $policy->save();

        // Old content: candidates of the age rule.
        $old = [
            [$projects, $marco, 1020, 'Kick-off meeting notes for the website redesign: goals, budget and the first milestones.'],
            [$projects, $giulia, 980, 'Draft budget for the 2024 conference, see the attached spreadsheet.', 'conference-budget-2024.xlsx'],
            [$projects, $admin, 930, 'Photos of the team workshop in Bologna.', 'workshop-bologna.jpg'],
            [$projects, $marco, 900, 'Reminder: timesheets for March are due on Friday.'],
            [$projects, $giulia, 870, 'Who can review the new navigation mock-ups before Thursday?'],
            [$announcements, $admin, 860, 'The office is closed on 15 August.'],
            [$announcements, $admin, 840, 'New opening hours of the canteen from September.'],
            [$community, $marco, 820, 'Does anybody have a spare HDMI adapter for room B?'],
            [$community, $giulia, 790, 'Lost and found: a blue umbrella in the meeting room.'],
            [$community, $marco, 760, 'Football on Thursday evening, who is in?', 'football-poster.png'],
            [$projects, $admin, 700, 'Minutes of the steering committee of 12 March.', 'minutes-steering-committee.pdf'],
            [$announcements, $admin, 650, 'Parking garage maintenance next week: please use the street.'],
        ];
        $posts = [];
        foreach ($old as $row) {
            $posts[] = $this->post(...$row);
        }

        // Kept by the checks.
        $travelPolicy = $this->post($announcements, $admin, 1100, 'Travel expense policy: what is refunded and how to ask for it.');
        Topic::attach($travelPolicy->content, [$policy]);
        $styleGuide = $this->post($projects, $giulia, 1000, 'Style guide of the website: colours, fonts and logo usage.', 'style-guide.pdf');
        $pinned = $this->post($announcements, $admin, 1200, 'Welcome! Read this first: how we use this platform.');
        $pinned->content->updateAttributes(['pinned' => 1]);

        // Recent content.
        $this->post($projects, $marco, 20, 'The new website is online! See the style guide we followed: '
            . $styleGuide->content->getUrl());
        $this->post($community, $giulia, 8, 'Christmas dinner on 18 December, please sign up by Friday.');
        $this->post($announcements, $admin, 3, 'Reminder: update your profile picture before the new directory goes live.');

        // The age rule in "delete" mode, with a trash of 14 days.
        $settings = $module->settings;
        $settings->set('mode', Module::MODE_PURGE);
        $settings->set('spaceScope', Module::SCOPE_ALL);
        $settings->set('retentionDays', 365);
        $settings->set('quarantineDays', 30);
        $settings->set('trashDays', 14);
        $settings->set('protectedTopics', 'Policy');

        // A history of daily runs for the statistics (before the real ones).
        $this->runHistory(150);

        $service = new RetentionService($module);
        $service->run();

        // Spread the quarantine dates, as if marked over the last weeks.
        $items = RetentionItem::find()->where(['status' => RetentionItem::STATUS_QUARANTINED])->orderBy(['id' => SORT_ASC])->all();
        foreach ($items as $i => $item) {
            $marked = time() - (28 - 2 * $i) * self::DAY - 3 * 3600;
            $item->updateAttributes([
                'marked_at' => date('Y-m-d H:i:s', $marked),
                'purge_after' => date('Y-m-d H:i:s', $marked + 30 * self::DAY),
            ]);
        }

        // Three are due: handed to the HumHub trash, deleted by HumHub the
        // following night, confirmed by the next run.
        RetentionItem::updateAll(['purge_after' => date('Y-m-d H:i:s', time() - self::DAY)], ['id' => array_map(static fn($item) => $item->id, array_slice($items, 0, 3))]);
        $service->handOverDue(10);
        (new PurgeDeletedContents())->run();
        $service->confirmDeleted();

        // An administrator restores one of them.
        $service->restore(RetentionItem::findOne($items[3]->id), $admin->id);

        // A user deletes a post: it waits in the trash of the module.
        $this->as($giulia);
        $mistake = $this->post($community, $giulia, 2, 'Draft: party playlist (posted in the wrong space, sorry)');
        $mistake->delete();
        $this->as($admin);

        // The latest daily run.
        $service->run();

        // For the summary of the preview: the two biggest content of the
        // trash are one due before the next daily run, one already handed to HumHub and
        // waiting for the next daily run.
        $waiting = RetentionItem::find()
            ->where(['status' => RetentionItem::STATUS_QUARANTINED, 'reason' => RetentionItem::REASON_AGE])
            ->orderBy(['files_size' => SORT_DESC, 'id' => SORT_ASC])
            ->limit(2)
            ->all();
        RetentionItem::updateAll(['purge_after' => date('Y-m-d H:i:s', DailyRun::next() - 3600)], ['id' => $waiting[0]->id]);
        RetentionItem::updateAll(['purge_after' => date('Y-m-d H:i:s', time() - 3600)], ['id' => $waiting[1]->id]);
        $service->handOverDue(1);

        // Old content created after the run: the preview shows what the
        // next run would do with it.
        $this->post($community, $marco, 600, 'Car pooling from the station for the summer event.');
        $this->post($projects, $giulia, 560, 'Feedback form of the 2024 conference.', 'conference-feedback.pdf');
        $this->post($announcements, $admin, 540, 'The printer on the second floor is out of order until Monday.');
        $this->post($community, $giulia, 520, 'Recipe of the lemon cake from the summer party, as promised.');

        // Much older content, years back, with every outcome of the checks.
        $this->post($announcements, $admin, 2950, 'Rules for booking the meeting rooms (first version).');
        $this->post($projects, $marco, 2600, 'Notes from the 2019 planning day.', 'planning-day-2019.pdf');
        $this->post($community, $giulia, 2300, 'Photos of the 2020 summer party.', 'summer-party-2020.jpg');
        $this->post($community, $marco, 1900, 'Selling my old bike, almost new. Write me if interested.');
        $conduct = $this->post($announcements, $admin, 2700, 'Code of conduct of the community: be kind, stay on topic.');
        Topic::attach($conduct->content, [$policy]);
        $faq = $this->post($projects, $giulia, 2400, 'Intranet FAQ: how to reset your password and change your e-mail.');
        $this->post($community, $marco, 5, 'Before asking, read the FAQ: ' . $faq->content->getUrl());
        $history = $this->post($announcements, $admin, 2100, 'A short history of our association, from 1998 to today.');
        $welcome = $this->post($community, $giulia, 4, 'Welcome to the new members of the association!');
        $this->as($marco);
        (new Comment([
            'message' => 'If you want to know more about us: ' . $history->content->getUrl(),
            'content_id' => $welcome->content->id,
        ]))->save();
        $this->as($admin);

        $this->stdout("Demo data created.\n");

        return ExitCode::OK;
    }

    private function user(string $username, string $firstname, string $lastname): User
    {
        $user = User::findOne(['username' => $username]);
        if ($user !== null) {
            return $user;
        }
        $user = new User();
        $user->username = $username;
        $user->email = $username . '@example.com';
        $user->status = User::STATUS_ENABLED;
        $user->language = '';
        $user->save();
        $user->profile->firstname = $firstname;
        $user->profile->lastname = $lastname;
        $user->profile->save();

        return $user;
    }

    private function space(string $name, string $description): Space
    {
        $space = new Space([
            'name' => $name,
            'description' => $description,
            'visibility' => Space::VISIBILITY_REGISTERED_ONLY,
            'join_policy' => Space::JOIN_POLICY_FREE,
        ]);
        $space->save();
        foreach ([2, 3] as $userId) {
            $space->addMember($userId);
        }

        return $space;
    }

    private function post(Space $space, User $author, int $daysAgo, string $message, ?string $file = null): Post
    {
        $this->as($author);
        $post = new Post($space, ['message' => $message]);
        $post->save();
        if ($file !== null) {
            $content = new FileContent([
                'file_name' => $file,
                'mime_type' => 'application/octet-stream',
                'newFileContent' => str_repeat('Demo file ' . $file . "\n", mt_rand(2000, 60000)),
            ]);
            $content->save();
            $post->fileManager->attach($content);
        }
        $date = date('Y-m-d H:i:s', time() - $daysAgo * self::DAY - mt_rand(0, 8 * 3600));
        Content::updateAll(['created_at' => $date, 'updated_at' => $date, 'stream_sort_date' => $date], ['id' => $post->content->id]);
        Post::updateAll(['created_at' => $date, 'updated_at' => $date], ['id' => $post->id]);
        $post->content->refresh();

        return $post;
    }

    private function as(User $user): void
    {
        Yii::$app->user->switchIdentity($user);
    }

    /**
     * Daily runs of the last $days days, ending yesterday.
     */
    private function runHistory(int $days): void
    {
        $reasons = ['Referenced in post', 'Referenced in comment', 'Protected topic', 'Reported', 'New comments'];
        for ($day = $days; $day >= 1; $day--) {
            $start = strtotime(date('Y-m-d 03:00:00', time() - $day * self::DAY)) + mt_rand(0, 600);
            $marked = mt_rand(0, 14);
            $deleted = mt_rand(0, 12);
            $vetoes = [];
            foreach ($reasons as $reason) {
                if (mt_rand(0, 3) === 0) {
                    $vetoes[$reason] = mt_rand(1, 6);
                }
            }
            (new RetentionRun([
                'started_at' => date('Y-m-d H:i:s', $start),
                'finished_at' => date('Y-m-d H:i:s', $start + mt_rand(4, 95)),
                'trigger' => RetentionRun::TRIGGER_CRON,
                'mode' => $day > 100 ? Module::MODE_MARK : Module::MODE_PURGE,
                'checked' => $marked + array_sum($vetoes),
                'marked' => $marked,
                'vetoed' => array_sum($vetoes),
                'trashed' => $day > 100 ? 0 : $deleted,
                'deleted' => $day > 100 ? 0 : max(0, $deleted - mt_rand(0, 2)),
                'restored' => mt_rand(0, 9) === 0 ? 1 : 0,
                'kept' => mt_rand(0, 6) === 0 ? 1 : 0,
                'files_count' => $day > 100 ? 0 : $deleted * mt_rand(0, 2),
                'files_size' => $day > 100 ? 0 : $deleted * mt_rand(200_000, 9_000_000),
                'vetoes' => $vetoes === [] ? null : json_encode($vetoes),
            ]))->save(false);
        }
    }
}
