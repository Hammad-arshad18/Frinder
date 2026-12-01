<?php

namespace Database\Seeders;

use App\Models\MatchRecord;
use App\Models\Swipe;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Demo data around Lahore. Run explicitly with:
 *   php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    private const LAT = 31.520;

    private const LNG = 74.358;

    public function run(): void
    {
        $demo = User::factory()->near(self::LAT, self::LNG, 1)->create([
            'name' => 'Demo User',
            'email' => 'demo@frinder.test',
            'password' => 'password',
            'birthdate' => now()->subYears(26)->format('Y-m-d'),
            'gender' => 'male',
            'interested_in' => 'female',
            'city' => 'Lahore',
            'job_title' => 'Product designer',
            'bio' => 'Coffee, trails and bad puns. Swipe right if you can beat me at chess.',
            'interests' => ['Coffee', 'Hiking', 'Board games', 'Photography', 'Travel'],
            'prompts' => [
                ['question' => 'My ideal Sunday', 'answer' => 'Chai, a long walk and zero plans.'],
                ['question' => 'Green flags I look for', 'answer' => 'Kind to waiters.'],
            ],
            'max_distance_km' => 80,
            'age_min' => 18,
            'age_max' => 45,
            'last_active_at' => now(),
        ]);
        $this->photos($demo, 'demo');

        // Moderator account for the admin API.
        $admin = User::factory()->near(self::LAT, self::LNG, 5)->create([
            'name' => 'Mod',
            'email' => 'admin@frinder.test',
            'password' => 'password',
            'gender' => 'other',
            'interested_in' => 'everyone',
        ]);
        $admin->forceFill(['is_admin' => true, 'account_status' => User::STATUS_SHADOWBANNED])->save(); // never shown in decks

        $people = collect()
            ->merge(User::factory()->count(45)->near(self::LAT, self::LNG, 40)->create(['gender' => 'female', 'interested_in' => 'male']))
            ->merge(User::factory()->count(10)->near(self::LAT, self::LNG, 40)->create(['gender' => 'female', 'interested_in' => 'everyone']))
            ->merge(User::factory()->count(15)->near(self::LAT, self::LNG, 40)->create())
            // Far away (Karachi) — must never appear with an 80 km radius.
            ->merge(User::factory()->count(5)->near(24.861, 67.010, 15)->create(['gender' => 'female', 'interested_in' => 'male']));

        $people->each(fn (User $user) => $this->photos($user, "u{$user->id}"));

        $nearbyWomen = $people->filter(fn (User $u) => $u->gender === 'female' && $u->latitude > 30)->values();

        // A handful already like the demo user, so swiping right on them matches instantly.
        $nearbyWomen->slice(0, 6)->each(fn (User $user) => Swipe::create([
            'swiper_id' => $user->id, 'swiped_id' => $demo->id, 'type' => Swipe::LIKE,
        ]));

        // One super-liked the demo user — she shows up first in the deck.
        Swipe::create(['swiper_id' => $nearbyWomen[6]->id, 'swiped_id' => $demo->id, 'type' => Swipe::SUPER_LIKE]);

        // Two existing matches with a conversation already going.
        foreach ($nearbyWomen->slice(7, 2) as $i => $match) {
            Swipe::create(['swiper_id' => $demo->id, 'swiped_id' => $match->id, 'type' => Swipe::LIKE]);
            Swipe::create(['swiper_id' => $match->id, 'swiped_id' => $demo->id, 'type' => Swipe::LIKE]);
            $record = MatchRecord::between($demo->id, $match->id);
            $conversation = $record->conversation;

            $script = $i === 7
                ? [[$match, 'Hey! Your chess line made me laugh 😄'], [$demo, 'Ha, glad someone appreciates it. Do you play?'], [$match, 'Badly, but enthusiastically. Coffee and a game sometime?']]
                : [[$demo, 'Hi! I see you\'re into hiking too — favourite trail around here?']];

            foreach ($script as $n => [$sender, $body]) {
                $message = $conversation->messages()->create([
                    'sender_id' => $sender->id,
                    'body' => $body,
                    'read_at' => $sender->is($demo) ? now() : null,
                ]);
                $message->forceFill(['created_at' => now()->subMinutes(60 - $n * 7)])->save();
                $conversation->forceFill(['last_message_at' => $message->created_at])->save();
            }
        }
    }

    private function photos(User $user, string $seed): void
    {
        foreach (range(1, 3) as $position) {
            $user->photos()->create([
                'url' => "https://picsum.photos/seed/{$seed}-{$position}/600/800",
                'position' => $position,
                'status' => 'approved',
            ]);
        }
    }
}
