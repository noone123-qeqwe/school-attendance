<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class SendParentDigests extends Command
{
    protected $signature = 'app:send-parent-digests';
    protected $description = 'Send daily attendance summary digest emails to parents';

    public function handle()
    {
        $this->info('Starting parent daily digests...');
        $todayManila = now('Asia/Manila')->toDateString();
        $sentCount = 0;

        \App\Models\User::where('role', 'parent')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
            ->whereNotNull('email')
            ->whereHas('children', function ($q) use ($todayManila) {
                $q->where(fn ($c) => $c->where('users.is_active', true)->orWhereNull('users.is_active'))
                    ->where('users.student_registration_pending', false)
                    ->whereHas('attendances', fn ($a) => $a->where('date', $todayManila));
            })
            ->with(['children' => function ($q) use ($todayManila) {
                $q->where(fn ($c) => $c->where('users.is_active', true)->orWhereNull('users.is_active'))
                    ->where('users.student_registration_pending', false)
                    ->with(['attendances' => function ($a) use ($todayManila) {
                        $a->where('date', $todayManila)->with('subject');
                    }]);
            }])
            ->chunkById(100, function ($parents) use (&$sentCount) {
                foreach ($parents as $parent) {
                    $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];
                    if (($prefs['email_notifications'] ?? $prefs['email'] ?? true) === false) {
                        continue;
                    }

                    $digestData = [];
                    foreach ($parent->children as $child) {
                        if ($child->attendances->isNotEmpty()) {
                            $digestData[] = [
                                'child' => $child,
                                'attendances' => $child->attendances,
                            ];
                        }
                    }

                    if ($digestData !== [] && $parent->email) {
                        try {
                            \Illuminate\Support\Facades\Mail::to($parent->email)
                                ->send(new \App\Mail\ParentDailyDigest($parent, $digestData));
                            $sentCount++;
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning('Parent daily digest email failed', [
                                'parent_id' => $parent->id,
                                'error' => $e->getMessage(),
                            ]);
                            $this->error("Failed to send digest for parent #{$parent->id}.");
                        }
                    }
                }
            });

        $this->info("Completed sending {$sentCount} digests.");
    }
}
