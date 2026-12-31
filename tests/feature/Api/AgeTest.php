<?php

declare(strict_types=1);

use App\Libraries\AgeGate;
use Tests\Support\ApiTestCase;

/**
 * @internal
 */
final class AgeTest extends ApiTestCase
{
    private function yearsAgo(int $years, string $extra = ''): string
    {
        return date('Y-m-d', strtotime("-{$years} years {$extra}"));
    }

    private function setBirthDate(mixed $date): \CodeIgniter\Test\TestResponse
    {
        return $this->json('PUT', 'api/profile/birth-date', ['birth_date' => $date], 'user');
    }

    /** @return array{manga: int, chapter: int, comment: int} mangá 18+ já lido e comentado pelo usuário comum */
    private function adultManga(): array
    {
        $this->token();
        $userId  = (int) db_connect()->table('users')->orderBy('id', 'DESC')->get(1)->getRow('id');
        $manga   = $this->seedManga(['adult' => 1])['manga_id'];
        $now     = date('Y-m-d H:i:s');
        $chapter = $this->insert('chapters', ['manga_id' => $manga, 'number' => 1, 'created_at' => $now]);
        $comment = $this->insert('comments', ['manga_id' => $manga, 'user_id' => $userId, 'body' => 'Oi', 'created_at' => $now]);
        $this->insert('reading_history', ['manga_id' => $manga, 'chapter_id' => $chapter, 'user_id' => $userId, 'read_at' => $now]);

        return ['manga' => $manga, 'chapter' => $chapter, 'comment' => $comment];
    }

    public function testAgeLimitIsTheBirthday(): void
    {
        $this->assertTrue(AgeGate::isAdult($this->yearsAgo(18)));
        $this->assertFalse(AgeGate::isAdult($this->yearsAgo(18, '+1 day')));
        $this->assertFalse(AgeGate::isAdult(null));
    }

    public function testAdultMangaIsHiddenOnEveryRouteWithoutAge(): void
    {
        $ids  = $this->adultManga();
        $free = $this->seedManga()['manga_id'];

        foreach (['', '?sort=last_chapter', '?adult=1', '?search=Manga'] as $query) {
            $rows = $this->decode($this->getJson('api/mangas' . $query))['data'];
            $this->assertSame($query === '?adult=1' ? [] : [$free], array_column($rows, 'id'), $query);
        }

        $this->assertSame([], $this->decode($this->getJson('api/history'))['data']);

        foreach ([
            ['GET', "mangas/{$ids['manga']}"],
            ['GET', "mangas/{$ids['manga']}/chapters"],
            ['GET', "mangas/{$ids['manga']}/comments"],
            ['POST', "mangas/{$ids['manga']}/comments"],
            ['GET', "chapters/{$ids['chapter']}"],
            ['GET', "chapters/{$ids['chapter']}/comments"],
            ['POST', "chapters/{$ids['chapter']}/comments"],
            ['POST', "chapters/{$ids['chapter']}/view"],
            ['PUT', "chapters/{$ids['chapter']}/progress"],
            ['GET', "comments/{$ids['comment']}/replies"],
            ['POST', "comments/{$ids['comment']}/replies"],
            ['PUT', "comments/{$ids['comment']}/like"],
        ] as [$method, $path]) {
            $body = ['body' => 'x', 'page' => 1];
            $this->assertSame(404, $this->json($method, 'api/' . $path, $method === 'GET' ? [] : $body, 'user')
                ->response()->getStatusCode(), $method . ' ' . $path);
        }
    }

    public function testMinorStaysBlockedAndAdultSeesEverything(): void
    {
        $ids = $this->adultManga();

        $this->setBirthDate($this->yearsAgo(17))->assertStatus(200);
        $this->getJson('api/mangas/' . $ids['manga'])->assertStatus(404);
        $this->assertFalse($this->decode($this->getJson('api/profile'))['data']['can_view_adult']);

        db_connect()->table('users')->update(['birth_date' => $this->yearsAgo(18)], 'id > 0');
        $result = $this->getJson('api/mangas/' . $ids['manga']);
        $result->assertStatus(200);
        $this->assertTrue($this->decode($result)['data']['adult']);
        $this->getJson('api/chapters/' . $ids['chapter'])->assertStatus(200);
        $this->assertCount(1, $this->decode($this->getJson('api/history'))['data']);
        $this->assertTrue($this->decode($this->getJson('api/profile'))['data']['can_view_adult']);
    }

    public function testAdminSeesAdultMangaWithoutBirthDate(): void
    {
        $ids = $this->adultManga();
        $this->getJson('api/mangas/' . $ids['manga'], null, 'admin')->assertStatus(200);
        $this->assertCount(1, $this->decode($this->getJson('api/mangas?adult=1', null, 'admin'))['data']);
        $this->assertCount(0, $this->decode($this->getJson('api/mangas?adult=0', null, 'admin'))['data']);
        $this->getJson('api/mangas?adult=talvez', null, 'admin')->assertStatus(422);
    }

    public function testBirthDateIsValidatedAndSetOnce(): void
    {
        foreach (['2000-02-30', '01/01/2000', '1800-01-01', date('Y-m-d', strtotime('+1 day')), null, ['2000-01-01']] as $bad) {
            $this->setBirthDate($bad)->assertStatus(422);
        }

        $this->setBirthDate('2015-05-10')->assertStatus(200);
        $this->setBirthDate('1990-05-10')->assertStatus(409);
        $this->assertSame('2015-05-10', $this->decode($this->getJson('api/profile'))['data']['birth_date']);

        $userId = $this->decode($this->getJson('api/profile'))['data']['id'];
        $this->json('DELETE', "api/admin/users/{$userId}/birth-date", [], 'user')->assertStatus(403);
        // Só no teste: as requisições dividem o processo e o usuário anterior ficaria logado
        \Config\Services::resetSingle('auth');
        $this->json('DELETE', "api/admin/users/{$userId}/birth-date", [], 'admin')->assertStatus(200);
        $this->setBirthDate('1990-05-10')->assertStatus(200);
    }

    public function testRegisterSavesBirthDate(): void
    {
        $body = ['username' => 'novo.leitor', 'email' => 'novo@example.com', 'password' => 'Tr0vao&Lua77', 'password_confirm' => 'Tr0vao&Lua77'];

        $this->withBodyFormat('json')->call('POST', 'api/auth/register', $body + ['birth_date' => '2000-13-01'])->assertStatus(400);
        $this->withBodyFormat('json')->call('POST', 'api/auth/register', $body + ['birth_date' => '2000-01-31'])->assertStatus(201);
        $this->assertSame('2000-01-31', db_connect()->table('users')->where('username', 'novo.leitor')->get()->getRow('birth_date'));
    }

    public function testAdminMarksMangaAndDefaultIsAdult(): void
    {
        $seed = $this->seedManga();
        $path = 'api/mangas/' . $seed['manga_id'];

        $this->json('PATCH', $path, ['adult' => 'sim'])->assertStatus(422);
        $this->assertTrue($this->decode($this->json('PATCH', $path, ['adult' => true]))['data']['adult']);
        $this->getJson($path)->assertStatus(404);
        $this->assertFalse($this->decode($this->json('PATCH', $path, ['adult' => '0']))['data']['adult']);
        $this->getJson($path)->assertStatus(200);

        $result = $this->json('POST', 'api/mangas', [
            'names' => ['Sem marca'], 'author_id' => $seed['author_id'], 'type_id' => $seed['type_id'],
            'category_ids' => [$seed['category_id']], 'cover_url' => 'https://example.com/c.jpg',
        ]);
        $result->assertStatus(201);
        $this->assertTrue($this->decode($result)['data']['adult']);
    }
}
