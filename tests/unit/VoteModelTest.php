<?php

namespace Tests\Unit;

use App\Database\Migrations\AddUniqueVotePerUserAndIdea;
use App\Models\CategoryModel;
use App\Models\IdeaModel;
use App\Models\UserModel;
use App\Models\VoteModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class VoteModelTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $refresh   = true;
    protected $namespace = 'App';

    private int $userId;
    private int $ideaId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->userId = (int) model(UserModel::class)->createUser('U', 'u@example.com', 'secret123', 10, 0);
        $cat          = model(CategoryModel::class)->addCategory('C', 'd');
        $this->ideaId = model(IdeaModel::class)->addIdea('Votable idea here', 'a long enough description', $this->userId, $cat);
        model(IdeaModel::class)->update($this->ideaId, ['status' => 'considered']);
    }

    public function testCastVoteMovesCredits(): void
    {
        $this->assertTrue(model(VoteModel::class)->castVote($this->ideaId, $this->userId, 3));
        $this->assertSame(7, (int) model(UserModel::class)->find($this->userId)->votes);
        $this->assertSame(3, (int) model(IdeaModel::class)->find($this->ideaId)->votes);
    }

    public function testCastVoteUpdatesExisting(): void
    {
        $votes = model(VoteModel::class);
        $votes->castVote($this->ideaId, $this->userId, 1);
        $votes->castVote($this->ideaId, $this->userId, 3); // delta +2

        $this->assertSame(7, (int) model(UserModel::class)->find($this->userId)->votes);
        $this->assertSame(3, (int) model(IdeaModel::class)->find($this->ideaId)->votes);
        $this->assertSame(1, $votes->where('ideaid', $this->ideaId)->where('userid', $this->userId)->countAllResults());
    }

    public function testCastVoteRejectsOutOfRangeAndInsufficientBalance(): void
    {
        $votes = model(VoteModel::class);
        $this->assertFalse($votes->castVote($this->ideaId, $this->userId, 4));
        $this->assertFalse($votes->castVote($this->ideaId, $this->userId, 0));

        $poor = (int) model(UserModel::class)->createUser('Poor', 'poor@example.com', 'secret123', 1, 0);
        $this->assertFalse($votes->castVote($this->ideaId, $poor, 3), 'not enough vote balance');
    }

    public function testCastVoteRejectedOnCompletedIdea(): void
    {
        model(IdeaModel::class)->update($this->ideaId, ['status' => 'completed']);
        $this->assertFalse(model(VoteModel::class)->castVote($this->ideaId, $this->userId, 1));
    }

    public function testCastVoteRejectedOnIdeaAwaitingApproval(): void
    {
        model(IdeaModel::class)->update($this->ideaId, ['status' => 'new']);
        $this->assertFalse(model(VoteModel::class)->castVote($this->ideaId, $this->userId, 1));
        $this->assertSame(10, (int) model(UserModel::class)->find($this->userId)->votes);
    }

    public function testRejectedVoteLeavesTallyUntouched(): void
    {
        $poor = (int) model(UserModel::class)->createUser('Poor', 'poor@example.com', 'secret123', 1, 0);

        $this->assertFalse(model(VoteModel::class)->castVote($this->ideaId, $poor, 3));
        $this->assertSame(0, (int) model(IdeaModel::class)->find($this->ideaId)->votes, 'idea update rolled back');
        $this->assertSame(1, (int) model(UserModel::class)->find($poor)->votes);
        $this->assertNull(model(VoteModel::class)->forUserAndIdea($poor, $this->ideaId));
    }

    public function testDebitNeverOverdrawsBalance(): void
    {
        $users = model(UserModel::class);
        $this->assertFalse($users->addVotes($this->userId, -11));
        $this->assertTrue($users->addVotes($this->userId, -10));
        $this->assertSame(0, (int) $users->find($this->userId)->votes);
    }

    public function testRemoveVoteRefundsOnlyOnce(): void
    {
        $votes = model(VoteModel::class);
        $votes->castVote($this->ideaId, $this->userId, 3);
        $voteId = (int) $votes->forUserAndIdea($this->userId, $this->ideaId)->id;
        $other  = (int) model(UserModel::class)->createUser('Other', 'other@example.com', 'secret123', 10, 0);

        $this->assertFalse($votes->removeVote($voteId, $other), 'not their vote');
        $this->assertTrue($votes->removeVote($voteId, $this->userId));
        $this->assertFalse($votes->removeVote($voteId, $this->userId), 'already withdrawn');

        $this->assertSame(10, (int) model(UserModel::class)->find($this->userId)->votes);
        $this->assertSame(0, (int) model(IdeaModel::class)->find($this->ideaId)->votes);
    }

    public function testDatabaseRejectsSecondVoteRowForSameUserAndIdea(): void
    {
        model(VoteModel::class)->castVote($this->ideaId, $this->userId, 1);

        $this->expectException(DatabaseException::class);
        $this->db->table('votes')->insert(['ideaid' => $this->ideaId, 'userid' => $this->userId, 'number' => 2]);
    }

    public function testMigrationMergesDuplicateVotesAndRefundsCredits(): void
    {
        $migration = new AddUniqueVotePerUserAndIdea();
        $migration->down();

        // A double-spent vote: two rows, credits debited and counted twice.
        model(VoteModel::class)->castVote($this->ideaId, $this->userId, 2);
        $this->db->table('votes')->insert(['ideaid' => $this->ideaId, 'userid' => $this->userId, 'number' => 3]);
        model(UserModel::class)->addVotes($this->userId, -3);
        model(IdeaModel::class)->adjustVotes($this->ideaId, 3);

        $migration->up();

        $rows = $this->db->table('votes')->where('userid', $this->userId)->get()->getResult();
        $this->assertCount(1, $rows);
        $this->assertSame(2, (int) $rows[0]->number, 'the oldest row is kept');
        $this->assertSame(8, (int) model(UserModel::class)->find($this->userId)->votes);
        $this->assertSame(2, (int) model(IdeaModel::class)->find($this->ideaId)->votes);
        $this->assertArrayHasKey($this->db->DBPrefix . 'votes_one_per_user_idea', $this->db->getIndexData('votes'));
    }
}
