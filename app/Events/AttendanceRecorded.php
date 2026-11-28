<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AttendanceRecorded implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<int, int>  $parentUserIds
     */
    public function __construct(
        public readonly int $studentId,
        public readonly int $pointsAwarded,
        public readonly int $pointsBalance,
        public readonly string $attendanceDate,
        public readonly string $message,
        public readonly array $parentUserIds = []
    ) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('user.'.$this->studentId)];
        foreach ($this->parentUserIds as $parentId) {
            if ($parentId > 0) {
                $channels[] = new PrivateChannel('user.'.$parentId);
            }
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'attendance.recorded';
    }
}
