<?php

namespace Database\Seeders;

use App\Models\RecordComment;
use Illuminate\Database\Seeder;

class RecordCommentSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $comment = RecordComment::factory()->create(['body' => 'بررسی این رکورد را شروع کردم.']);
        RecordComment::factory()->for($comment->project)->for($comment->record)->for($comment->user)
            ->create(['body' => 'اطلاعات رکورد بررسی شد.']);
    }
}
