<?php

namespace Tests\Feature;

use App\Models\CommunityItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommunityIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_community_list_returns_only_published_items_in_newest_order_and_exact_shape(): void
    {
        $older = $this->createItem(
            CommunityItem::TYPE_ANNOUNCEMENT,
            CommunityItem::STATUS_PUBLISHED,
            'Older announcement',
            '2026-11-29 08:00:00',
        );
        $sameTimeFirst = $this->createItem(
            CommunityItem::TYPE_ADVISORY,
            CommunityItem::STATUS_PUBLISHED,
            'Same time first',
            '2026-11-30 08:00:00',
        );
        $sameTimeLast = $this->createItem(
            CommunityItem::TYPE_EMERGENCY_ALERT,
            CommunityItem::STATUS_PUBLISHED,
            'Same time last',
            '2026-11-30 08:00:00',
        );
        $this->createItem(
            CommunityItem::TYPE_ANNOUNCEMENT,
            CommunityItem::STATUS_DRAFT,
            'Draft item',
            '2026-12-01 08:00:00',
        );
        $this->createItem(
            CommunityItem::TYPE_ANNOUNCEMENT,
            CommunityItem::STATUS_ARCHIVED,
            'Archived item',
            '2026-12-02 08:00:00',
        );

        $response = $this->actingAs($this->createVolunteer())
            ->getJson('/api/community')
            ->assertOk()
            ->assertJsonPath('message', 'OK');

        $expected = collect([$sameTimeLast, $sameTimeFirst, $older])
            ->map(fn (CommunityItem $item) => $this->resourceShape($item->fresh()))
            ->all();

        $this->assertSame(['data', 'message'], array_keys($response->json()));
        $this->assertSame($expected, $response->json('data'));
    }

    public function test_community_list_can_filter_by_type(): void
    {
        $announcement = $this->createItem(
            CommunityItem::TYPE_ANNOUNCEMENT,
            CommunityItem::STATUS_PUBLISHED,
            'Announcement',
            '2026-11-30 08:00:00',
        );
        $this->createItem(
            CommunityItem::TYPE_ADVISORY,
            CommunityItem::STATUS_PUBLISHED,
            'Advisory',
            '2026-11-30 09:00:00',
        );
        $this->createItem(
            CommunityItem::TYPE_ANNOUNCEMENT,
            CommunityItem::STATUS_DRAFT,
            'Draft announcement',
            '2026-11-30 10:00:00',
        );

        $response = $this->actingAs($this->createVolunteer())
            ->getJson('/api/community?type=announcement')
            ->assertOk()
            ->assertJsonPath('message', 'OK');

        $this->assertSame(
            [$announcement->id],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_community_list_requires_authentication(): void
    {
        $this->getJson('/api/community')->assertUnauthorized();
    }

    public function test_community_list_forbids_unapproved_inactive_and_admin_accounts(): void
    {
        $users = [
            $this->createVolunteer(['status' => User::STATUS_PENDING]),
            $this->createVolunteer(['status' => User::STATUS_REJECTED]),
            $this->createVolunteer(['is_active' => false]),
            User::factory()->create([
                'role' => User::ROLE_ADMIN,
                'status' => User::STATUS_APPROVED,
                'is_active' => true,
            ]),
            User::factory()->create([
                'role' => User::ROLE_SUPERADMIN,
                'status' => User::STATUS_APPROVED,
                'is_active' => true,
            ]),
        ];

        foreach ($users as $user) {
            $this->actingAs($user)
                ->getJson('/api/community')
                ->assertForbidden();
        }
    }

    public function test_community_list_validates_type_filter(): void
    {
        $this->actingAs($this->createVolunteer())
            ->getJson('/api/community?type=invalid')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The given data was invalid.')
            ->assertJsonValidationErrors(['type']);
    }

    private function createItem(string $type, string $status, string $title, string $publishedAt): CommunityItem
    {
        return CommunityItem::create([
            'type' => $type,
            'title' => $title,
            'body' => 'Details for '.$title.'.',
            'status' => $status,
            'published_by' => null,
            'published_at' => $publishedAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceShape(CommunityItem $item): array
    {
        return [
            'id' => $item->id,
            'type' => $item->type,
            'title' => $item->title,
            'body' => $item->body,
            'status' => $item->status,
            'published_by' => $item->published_by,
            'published_at' => $item->published_at?->toIso8601String(),
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    private function createVolunteer(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
    }
}
