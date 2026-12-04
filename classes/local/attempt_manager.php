<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_aibranchedscenario\local;

use context_module;
use moodle_exception;
use stdClass;

/**
 * Server-authoritative attempt engine.
 *
 * The browser never sends metrics, scores or node payloads. It sends the id of the
 * choice it believes it is on, and this class decides whether that choice is legal
 * for the attempt's current node, what it does to the metrics, and where it leads.
 *
 * @package    mod_aibranchedscenario
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attempt_manager {
    /** @var string Attempt in progress. */
    const STATUS_INPROGRESS = 'inprogress';

    /** @var string Attempt finished. */
    const STATUS_FINISHED = 'finished';

    /** @var string Attempt abandoned by a new replay. */
    const STATUS_ABANDONED = 'abandoned';

    /** @var stdClass The activity instance record. */
    protected $scenario;

    /** @var stdClass The published revision record used by this attempt. */
    protected $revision;

    /** @var array Decoded, validated scenario definition. */
    protected $definition;

    /** @var array Node lookup keyed by node id. */
    protected $nodes = [];

    /**
     * @var int Which rung of the ladder this manager is serving.
     *
     * An activity holds schema::TIERS scenarios now. Everything an attempt does - which
     * revision it binds to, which attempt number it gets, which of a learner's attempts
     * count against the limit - is per rung, because a learner climbing the ladder is
     * doing three separate scenarios rather than three tries at one.
     */
    protected $tier = 1;

    /**
     * Constructor.
     *
     * @param stdClass $scenario Activity instance record.
     * @param stdClass $revision Published revision record.
     */
    public function __construct(stdClass $scenario, stdClass $revision) {
        $this->scenario = $scenario;
        $this->revision = $revision;
        // Read from the revision rather than passed in, so a manager can never be serving
        // one rung while bound to another's content.
        $this->tier = max(1, (int)($revision->tier ?? 1));
        $decoded = json_decode($revision->scenariojson, true);
        if (!is_array($decoded)) {
            throw new moodle_exception('error:revisionunreadable', 'mod_aibranchedscenario');
        }
        $this->definition = $decoded;
        foreach ($this->definition['nodes'] as $node) {
            $this->nodes[$node['id']] = $node;
        }
    }

    /**
     * Build the manager for an activity instance, using its current published revision.
     *
     * @param stdClass $scenario Activity instance record.
     * @param int $tier
     * @return self
     */
    public static function for_scenario(stdClass $scenario, int $tier = 1): self {
        // Asked of scenario_manager rather than worked out here: which revision a rung is
        // serving is the ladder's business, and two places answering it is how they come
        // to disagree.
        $revision = scenario_manager::get_current_revision($scenario, $tier);
        if (!$revision) {
            throw new moodle_exception('error:notpublished', 'mod_aibranchedscenario');
        }
        return new self($scenario, $revision);
    }

    /**
     * Which rung of the ladder this manager is serving.
     *
     * @return int
     */
    public function get_tier(): int {
        return $this->tier;
    }

    /**
     * Build the manager bound to the revision a given attempt started on.
     *
     * @param stdClass $scenario Activity instance record.
     * @param stdClass $attempt Attempt record.
     * @return self
     */
    public static function for_attempt(stdClass $scenario, stdClass $attempt): self {
        global $DB;
        $revision = $DB->get_record('aibranchedscenario_revisions', ['id' => $attempt->revisionid], '*', MUST_EXIST);
        return new self($scenario, $revision);
    }

    /**
     * Get the decoded scenario definition.
     *
     * @return array
     */
    public function get_definition(): array {
        return $this->definition;
    }

    /**
     * Get the revision record this manager is bound to.
     *
     * @return stdClass
     */
    public function get_revision(): stdClass {
        return $this->revision;
    }

    /**
     * Fetch a node by id.
     *
     * @param string $nodeid Node identifier.
     * @return array|null
     */
    public function get_node(string $nodeid): ?array {
        return $this->nodes[$nodeid] ?? null;
    }

    /**
     * Load an attempt owned by the given user, or null.
     *
     * @param int $attemptid Attempt id.
     * @param int $userid Owning user id.
     * @return stdClass|null
     */
    public static function get_owned_attempt(int $attemptid, int $userid): ?stdClass {
        global $DB;
        $attempt = $DB->get_record('aibranchedscenario_attempts', ['id' => $attemptid], '*', IGNORE_MISSING);
        if (!$attempt || (int)$attempt->userid !== $userid) {
            return null;
        }
        return $attempt;
    }

    /**
     * Return the learner's in-progress attempt, if any.
     *
     * @param int $userid User id.
     * @return stdClass|null
     */
    public function get_open_attempt(int $userid): ?stdClass {
        global $DB;
        $records = $DB->get_records(
            'aibranchedscenario_attempts',
            [
                'scenarioid' => $this->scenario->id,
                'tier'       => $this->tier,
                'userid'     => $userid,
                'status'     => self::STATUS_INPROGRESS,
            ],
            'attemptno DESC',
            '*',
            0,
            1
        );
        return $records ? reset($records) : null;
    }

    /**
     * Return all attempts by a user, newest first.
     *
     * @param int $userid User id.
     * @return stdClass[]
     */
    public function get_user_attempts(int $userid): array {
        global $DB;
        return $DB->get_records(
            'aibranchedscenario_attempts',
            [
                'scenarioid' => $this->scenario->id,
                'tier'       => $this->tier,
                'userid'     => $userid,
            ],
            'attemptno DESC'
        );
    }

    /**
     * Count attempts a user has already started.
     *
     * @param int $userid User id.
     * @return int
     */
    /**
     * Put one attempt beyond use, without starting another.
     *
     * Needed where an attempt cannot be played at all - a node missing from its own
     * revision - so the learner is not left holding something that can never finish and
     * can never be replaced.
     *
     * @param stdClass $attempt The attempt.
     * @return void
     */
    public function abandon_attempt(stdClass $attempt): void {
        global $DB;
        if ($attempt->status !== self::STATUS_INPROGRESS) {
            return;
        }
        $attempt->status = self::STATUS_ABANDONED;
        $attempt->timemodified = time();
        $DB->update_record('aibranchedscenario_attempts', $attempt);
    }

    /**
     * How many attempts this user has spent on this scenario.
     *
     * @param int $userid The learner.
     * @return int Attempts that count against the allowance.
     */
    public function count_user_attempts(int $userid): int {
        global $DB;
        // ABANDONED ATTEMPTS DO NOT COUNT.
        //
        // This counted every row, and Replay abandons the open attempt to start a fresh
        // one - so a learner who restarted twice to re-read the opening had spent all three
        // of their attempts and finished none of them. No grade, no completion, and nothing
        // on screen explaining where their attempts went. What the setting means to a
        // teacher is how many times a learner may GO THROUGH the scenario, not how many
        // times they may press a button.
        // Per rung, like everything else about an attempt. The attempt limit is how many
        // times a learner may go through A SCENARIO; counting across the ladder would let
        // three tries at the foundation one lock them out of the other two entirely.
        return $DB->count_records_select(
            'aibranchedscenario_attempts',
            'scenarioid = :sid AND tier = :tier AND userid = :uid AND status <> :abandoned',
            [
                'sid' => $this->scenario->id,
                'tier' => $this->tier,
                'uid' => $userid,
                'abandoned' => self::STATUS_ABANDONED,
            ]
        );
    }

    /**
     * The most recently finished attempt, if there is one.
     *
     * A learner who completes the scenario, closes the tab and comes back tomorrow to
     * re-read their debrief used to be shown one button, "Begin the scenario". Pressing
     * it spent another of a limited allowance and put the earlier result out of reach
     * for good; with one attempt allowed it threw an error and the result was simply
     * gone. Their own finished attempt is theirs to look at again.
     *
     * @param int $userid User id.
     * @return stdClass|null
     */
    public function get_last_finished_attempt(int $userid): ?stdClass {
        global $DB;

        $records = $DB->get_records(
            'aibranchedscenario_attempts',
            ['scenarioid' => $this->scenario->id, 'userid' => $userid, 'status' => self::STATUS_FINISHED],
            'attemptno DESC',
            '*',
            0,
            1
        );
        return $records ? reset($records) : null;
    }

    /**
     * Whether the user may start a further attempt.
     *
     * @param int $userid User id.
     * @return bool
     */
    public function can_start_new_attempt(int $userid): bool {
        if (empty($this->scenario->maxattempts)) {
            return true;
        }
        return $this->count_user_attempts($userid) < (int)$this->scenario->maxattempts;
    }

    /**
     * Resume the learner's open attempt or start a new one.
     *
     * @param int $userid User id.
     * @param bool $forcenew Start a new attempt even when one is open.
     * @return stdClass Attempt record.
     */
    public function start_or_resume(int $userid, bool $forcenew = false): stdClass {
        global $DB;

        if (!$forcenew) {
            $open = $this->get_open_attempt($userid);
            if ($open) {
                return $open;
            }
        }

        if (!$this->can_start_new_attempt($userid)) {
            throw new moodle_exception('error:noattemptsleft', 'mod_aibranchedscenario');
        }

        $transaction = $DB->start_delegated_transaction();

        if ($forcenew) {
            $open = $this->get_open_attempt($userid);
            if ($open) {
                $open->status = self::STATUS_ABANDONED;
                $open->timemodified = time();
                $DB->update_record('aibranchedscenario_attempts', $open);
            }
        }

        // Counted per rung: the learner's first go at the intermediate scenario is attempt
        // one of that scenario, not attempt four of the activity. Counting across the whole
        // ladder would also collide with the unique index, which is per rung.
        $max = (int)$DB->get_field_sql(
            'SELECT MAX(attemptno) FROM {aibranchedscenario_attempts}
                WHERE scenarioid = ? AND tier = ? AND userid = ?',
            [$this->scenario->id, $this->tier, $userid]
        );

        $opening = $this->definition['openingmetrics'];
        $attempt = (object)[
            'scenarioid'   => $this->scenario->id,
            'revisionid'   => $this->revision->id,
            'tier'         => $this->tier,
            'userid'       => $userid,
            'attemptno'    => $max + 1,
            'status'       => self::STATUS_INPROGRESS,
            'currentnode'  => $this->definition['startnode'],
            'statejson'    => json_encode(['visited' => [$this->definition['startnode']], 'decisions' => 0]),
            'engagement'   => $opening['engagement'],
            'trust'        => $opening['trust'],
            'tension'      => $opening['tension'],
            'presence'     => 0,
            'adaptability' => 0,
            'empathy'      => 0,
            'clarity'      => 0,
            'score'        => null,
            'outcome'      => '',
            'timestarted'  => time(),
            'timemodified' => time(),
            'timefinished' => 0,
        ];
        $attempt->id = $DB->insert_record('aibranchedscenario_attempts', $attempt);

        $transaction->allow_commit();
        return $attempt;
    }

    /**
     * Apply a learner's choice to an attempt.
     *
     * The submission is idempotent: replaying the same sequence number with the same
     * choice returns the state that submission produced instead of appending again.
     *
     * @param stdClass $attempt Attempt record (by reference, updated in place).
     * @param string $nodeid Node the browser believes it is on.
     * @param string $choiceid Chosen choice id.
     * @param int $seq Client sequence number, starting at 1.
     * @param bool $unsure Whether the learner said they were not sure, before they saw the outcome.
     * @return array Result payload with the consequence, feedback and next node.
     */
    public function submit_choice(
        stdClass &$attempt,
        string $nodeid,
        string $choiceid,
        int $seq,
        bool $unsure = false
    ): array {
        global $DB;

        // Always work from the stored row. A retried request arrives in a fresh PHP
        // process, so the caller's copy of the attempt cannot be trusted to be current.
        $attempt = $DB->get_record('aibranchedscenario_attempts', ['id' => $attempt->id], '*', MUST_EXIST);

        // Idempotency: an identical replay of an already recorded step is answered from the log.
        $existing = $DB->get_record('aibranchedscenario_events', ['attemptid' => $attempt->id, 'seq' => $seq]);
        if ($existing) {
            if ($existing->nodeid !== $nodeid || $existing->choiceid !== $choiceid) {
                throw new moodle_exception('error:sequenceconflict', 'mod_aibranchedscenario');
            }
            return $this->replay_event($attempt, $existing);
        }

        if ($attempt->status !== self::STATUS_INPROGRESS) {
            throw new moodle_exception('error:attemptnotopen', 'mod_aibranchedscenario');
        }

        $expectedseq = (int)$DB->count_records('aibranchedscenario_events', ['attemptid' => $attempt->id]) + 1;
        if ($seq !== $expectedseq) {
            throw new moodle_exception('error:sequenceconflict', 'mod_aibranchedscenario');
        }

        if ($attempt->currentnode !== $nodeid) {
            throw new moodle_exception('error:wrongnode', 'mod_aibranchedscenario');
        }

        $node = $this->get_node($nodeid);
        if (!$node) {
            throw new moodle_exception('error:unknownnode', 'mod_aibranchedscenario');
        }

        $choice = null;
        foreach ($node['choices'] as $candidate) {
            if ($candidate['id'] === $choiceid) {
                $choice = $candidate;
                break;
            }
        }
        if ($choice === null) {
            throw new moodle_exception('error:unknownchoice', 'mod_aibranchedscenario');
        }

        $transaction = $DB->start_delegated_transaction();

        $before = [
            'engagement' => (int)$attempt->engagement,
            'trust'      => (int)$attempt->trust,
            'tension'    => (int)$attempt->tension,
        ];

        // The readings move by the effect as written, and the SCENARIO LENGTH IS WHAT MAKES
        // THAT SAFE.
        //
        // For one release these were scaled. A teacher could pick anywhere from three
        // decisions to eight while the service wrote its effects at one size, so the same
        // numbers behaved like two different activities at the two ends of that range: at
        // three decisions a learner who got everything wrong finished with engagement at
        // 14 and a total failure never looked like one; at eight it hit the floor on the
        // fifth and the last three decisions moved nothing. Scaling against a five-decision
        // reference fixed it.
        //
        // The length is fixed at five now - see schema::DECISIONS - so that reference IS
        // the length, the multiplier is always one, and the scaling is an identity function
        // dressed as a safeguard. It is gone rather than kept: machinery whose interesting
        // case can no longer occur is not a safety net, it is the next thing to be wrong
        // about. The properties it existed to guarantee are checked directly instead.
        foreach (schema::metrics() as $metric) {
            $moved = (int)$attempt->{$metric} + (int)$choice['effects'][$metric];
            $attempt->{$metric} = max(0, min(100, $moved));
        }
        foreach (schema::skills() as $skill) {
            $attempt->{$skill} = (int)$attempt->{$skill} + (int)$choice['skills'][$skill];
        }

        $state = $this->decode_state($attempt);
        if ($node['type'] === 'decision') {
            $state['decisions'] = (int)($state['decisions'] ?? 0) + 1;
            // How many of each kind of call they have made, which is what lets a scenario
            // escalate after three poor ones rather than merely react to the last.
            $signal = (string)($choice['signal'] ?? 'neutral');
            $state['signals'][$signal] = (int)($state['signals'][$signal] ?? 0) + 1;
        }
        // The facts this choice sets about the world. A flag set here is why a screen two
        // stages later reads the way it does - the difference between a scenario that
        // scores you and one that remembers you.
        foreach ((array)($choice['setflags'] ?? []) as $flag => $value) {
            $state['flags'][$flag] = (bool)$value;
        }

        $nextid = $this->resolve_target($choice['next'], $attempt, $state, $node);
        $state['visited'][] = $nextid;
        $state['visited'] = array_values(array_unique($state['visited']));

        $attempt->currentnode = $nextid;
        $attempt->statejson = json_encode($state);
        $attempt->timemodified = time();

        $event = (object)[
            'attemptid'   => $attempt->id,
            'seq'         => $seq,
            'nodeid'      => $nodeid,
            'choiceid'    => $choiceid,
            'nextnodeid'  => $nextid,
            'signaltype'  => $choice['signal'],
            'engagement'  => (int)$attempt->engagement,
            'trust'       => (int)$attempt->trust,
            'tension'     => (int)$attempt->tension,
            // RECORDED BEFORE THE OUTCOME IS KNOWN, which is the only thing that makes it
            // worth anything. Asked afterwards it would be a memory of how sure they were,
            // edited by having just been told whether they were right.
            'unsure'      => $unsure ? 1 : 0,
            'timecreated' => time(),
        ];
        $event->id = $DB->insert_record('aibranchedscenario_events', $event);

        $nextnode = $this->get_node($nextid);
        $finished = $nextnode !== null && $nextnode['type'] === 'outcome';
        if ($finished) {
            $this->mark_finished($attempt, $nextnode['outcome']);
        } else {
            $DB->update_record('aibranchedscenario_attempts', $attempt);
        }

        $transaction->allow_commit();

        return [
            'consequence' => $choice['consequence'],
            'feedback'    => $choice['feedback'],
            'signal'      => $choice['signal'],
            'principle'   => $this->principle_title($choice['principleid']),
            'before'      => $before,
            'after'       => [
                'engagement' => (int)$attempt->engagement,
                'trust'      => (int)$attempt->trust,
                'tension'    => (int)$attempt->tension,
            ],
            'nextnodeid'  => $nextid,
            'finished'    => $finished,
            'seq'         => $seq,
        ];
    }

    /**
     * Rebuild the response for an already recorded event, so a retried request is safe.
     *
     * @param stdClass $attempt Attempt record.
     * @param stdClass $event Stored event.
     * @return array
     */
    protected function replay_event(stdClass $attempt, stdClass $event): array {
        global $DB;
        $node = $this->get_node($event->nodeid);
        $choice = null;
        if ($node) {
            foreach ($node['choices'] as $candidate) {
                if ($candidate['id'] === $event->choiceid) {
                    $choice = $candidate;
                    break;
                }
            }
        }
        $previous = $DB->get_record(
            'aibranchedscenario_events',
            ['attemptid' => $attempt->id, 'seq' => $event->seq - 1]
        );
        $before = $previous
            ? ['engagement' => (int)$previous->engagement, 'trust' => (int)$previous->trust,
                'tension' => (int)$previous->tension]
            : $this->definition['openingmetrics'];
        $nextnode = $this->get_node($event->nextnodeid);
        return [
            'consequence' => $choice['consequence'] ?? '',
            'feedback'    => $choice['feedback'] ?? '',
            'signal'      => $event->signaltype,
            'principle'   => $this->principle_title($choice['principleid'] ?? ''),
            'before'      => $before,
            'after'       => ['engagement' => (int)$event->engagement, 'trust' => (int)$event->trust,
                'tension' => (int)$event->tension],
            'nextnodeid'  => $event->nextnodeid,
            'finished'    => $nextnode !== null && $nextnode['type'] === 'outcome',
            'seq'         => (int)$event->seq,
        ];
    }

    /**
     * Resolve a choice target, including the automatic outcome target.
     *
     * @param string $target Declared target.
     * @param stdClass $attempt Attempt record with current skill totals.
     * @param array $state Decoded attempt state.
     * @param array|null $from
     * @return string Node id.
     */
    protected function resolve_target(
        string $target,
        stdClass $attempt,
        array $state,
        ?array $from = null
    ): string {
        if ($target !== schema::auto_target() && isset($this->nodes[$target])) {
            return $target;
        }

        // The automatic target means "wherever this scenario goes next", and for a scene
        // in the middle of the story that is the next stage, not the ending. Resolving it
        // straight to an ending sent a learner from decision one to the debrief and left
        // every scene after it unreachable - which is what an author writing "auto" on
        // every choice actually got. Only when nothing follows, as on the closing beat,
        // does it mean the ending this learner has earned.
        $onward = self::next_stage_node($this->definition['nodes'] ?? [], $from);
        if ($onward !== '') {
            return $onward;
        }

        $band = $this->score_band($this->calculate_score($attempt, $state));
        $fallback = '';
        foreach ($this->definition['nodes'] as $node) {
            if ($node['type'] !== 'outcome') {
                continue;
            }
            $fallback = $fallback ?: $node['id'];
            if ($node['outcome'] === $band) {
                return $node['id'];
            }
        }
        if ($fallback === '') {
            throw new moodle_exception('error:nooutcomenode', 'mod_aibranchedscenario');
        }
        return $fallback;
    }

    /**
     * The node that follows this one by stage, if the scenario has one.
     *
     * Shared with the validator so that what is reachable and what is actually reached
     * cannot drift apart: the lowest stage number above this node's, and the first node
     * at it that is not an ending.
     *
     * @param array $nodes All nodes, in document order.
     * @param array|null $from The node being left, or null.
     * @return string A node id, or an empty string when nothing follows.
     */
    public static function next_stage_node(array $nodes, ?array $from): string {
        if (!$from) {
            return '';
        }
        $stage = (int)($from['stage'] ?? 0);
        $best = null;
        $bestid = '';
        foreach ($nodes as $node) {
            if ($node['type'] === 'outcome' || $node['id'] === $from['id']) {
                continue;
            }
            $candidate = (int)($node['stage'] ?? 0);
            if ($candidate <= $stage) {
                continue;
            }
            if ($best === null || $candidate < $best) {
                $best = $candidate;
                $bestid = $node['id'];
            }
        }
        return $bestid;
    }

    /**
     * Turn a percentage score into an outcome band.
     *
     * @param float $percent Score out of 100.
     * @return string One of the outcome bands.
     */
    public function score_band(float $percent): string {
        if ($percent >= 75.0) {
            return 'strong';
        }
        if ($percent >= 50.0) {
            return 'mixed';
        }
        return 'highrisk';
    }

    /**
     * Calculate the attempt's score as a percentage of the best available on its own path.
     *
     * Every decision offers each of the four skills a delta in the range -2..+2, so a
     * path of N decisions spans -8N..+8N. The score maps that span onto 0..100.
     *
     * @param stdClass $attempt Attempt record.
     * @param array|null $state Decoded state, loaded when omitted.
     * @return float Percentage 0..100.
     */
    public function calculate_score(stdClass $attempt, ?array $state = null): float {
        $state = $state ?? $this->decode_state($attempt);
        $decisions = max(1, (int)($state['decisions'] ?? 0));
        $span = $decisions * count(schema::skills()) * schema::MAX_SKILL_DELTA;
        $raw = 0;
        foreach (schema::skills() as $skill) {
            $raw += (int)$attempt->{$skill};
        }
        $raw = max(-$span, min($span, $raw));
        return round((($raw + $span) / (2 * $span)) * 100, 5);
    }

    /**
     * Mark an attempt finished, store its score and update completion and grades.
     *
     * @param stdClass $attempt Attempt record, updated in place.
     * @param string $outcome Outcome band reached.
     * @return void
     */
    public function mark_finished(stdClass &$attempt, string $outcome): void {
        global $DB;
        $attempt->status = self::STATUS_FINISHED;
        $attempt->outcome = schema::in_list($outcome, schema::outcomes()) ? $outcome : 'mixed';
        $attempt->score = $this->calculate_score($attempt);
        $attempt->timefinished = time();
        $attempt->timemodified = time();
        $DB->update_record('aibranchedscenario_attempts', $attempt);
    }

    /**
     * Decode the attempt state blob defensively.
     *
     * @param stdClass $attempt Attempt record.
     * @return array
     */
    public function decode_state(stdClass $attempt): array {
        $state = json_decode((string)$attempt->statejson, true);
        if (!is_array($state)) {
            $state = [];
        }
        if (!isset($state['visited']) || !is_array($state['visited'])) {
            $state['visited'] = [];
        }
        if (!isset($state['decisions'])) {
            $state['decisions'] = 0;
        }
        // An attempt started before flags existed has neither key, and every condition
        // written against them must simply be false rather than throw.
        if (!isset($state['flags']) || !is_array($state['flags'])) {
            $state['flags'] = [];
        }
        if (!isset($state['signals']) || !is_array($state['signals'])) {
            $state['signals'] = [];
        }
        return $state;
    }

    /**
     * Look up the title of a decision principle.
     *
     * @param string $principleid Principle id.
     * @return string Empty string when unknown.
     */
    public function principle_title(string $principleid): string {
        if ($principleid === '') {
            return '';
        }
        foreach ($this->definition['principles'] as $principle) {
            if ($principle['id'] === $principleid) {
                return $principle['title'];
            }
        }
        return '';
    }

    /**
     * Ordered event log for an attempt.
     *
     * @param int $attemptid Attempt id.
     * @return stdClass[]
     */
    public static function get_events(int $attemptid): array {
        global $DB;
        return $DB->get_records('aibranchedscenario_events', ['attemptid' => $attemptid], 'seq ASC');
    }

    /**
     * Build the journey shown in the debrief: each decision, what was chosen and what followed.
     *
     * @param stdClass $attempt Attempt record.
     * @return array
     */
    public function build_journey(stdClass $attempt): array {
        $journey = [];
        foreach (self::get_events((int)$attempt->id) as $event) {
            $node = $this->get_node($event->nodeid);
            if (!$node) {
                continue;
            }
            $chosen = null;
            foreach ($node['choices'] as $choice) {
                if ($choice['id'] === $event->choiceid) {
                    $chosen = $choice;
                    break;
                }
            }
            if (!$chosen) {
                continue;
            }
            // A beat has one way on, so its event records the learner pressing Continue.
            // Listed among the decisions it produced entries like "Continue to the next
            // decision point" with nothing to say about them, and pushed the numbering out
            // of step with the decision count printed directly above the list.
            if (count($node['choices']) < 2) {
                continue;
            }
            $journey[] = [
                'seq'         => count($journey) + 1,
                'nodetitle'   => $node['title'] !== '' ? $node['title'] : $node['id'],
                'choicetext'  => $chosen['text'],
                'signal'      => $chosen['signal'],
                // Whether somebody was leaning on the learner when they decided this.
                // Pressure lives in the scene as a spoken line, so this is the same fact
                // the content standard asks an author to put there, read back out.
                'underpressure' => trim((string)($node['facilitatorspeech'] ?? '')) !== '',
                'consequence' => $chosen['consequence'],
                'feedback'    => $chosen['feedback'],
                // Carried so the debrief can find the clip already recorded for this
                // choice rather than a second one being generated for the same words.
                'choiceid'    => $chosen['id'],
                'principle'   => $this->principle_title($chosen['principleid']),
            ];
        }
        return $journey;
    }

    /**
     * The wording this node should show THIS learner, given what they have done.
     *
     * First match wins, in the order the author wrote them, so a scenario reads top to
     * bottom like the rules it is describing: the most specific case first, the general
     * one last. A node with no matching variant shows its own text, which is every node in
     * every scenario written before v2.4.0.
     *
     * @param array $node The node being rendered.
     * @param stdClass $attempt The attempt, for the readings.
     * @param array $state Decoded attempt state, for the flags and counts.
     * @return array|null The variant to show, or null for the node's own text.
     */
    public function variant_for(array $node, stdClass $attempt, array $state): ?array {
        foreach ((array)($node['variants'] ?? []) as $variant) {
            if (self::condition_holds((array)($variant['when'] ?? []), $attempt, $state)) {
                return $variant;
            }
        }
        return null;
    }

    /**
     * Does one variant condition hold for this attempt?
     *
     * Three shapes and no more - see validator::condition() for why the language is kept
     * small. An unrecognised condition is FALSE rather than true: a screen that fails to
     * appear is a scenario reading slightly flat, and a screen that appears when it should
     * not is a scenario telling a learner something that did not happen to them.
     *
     * @param array $when The normalised condition.
     * @param stdClass $attempt The attempt, for the readings.
     * @param array $state Decoded attempt state.
     * @return bool
     */
    public static function condition_holds(array $when, stdClass $attempt, array $state): bool {
        if (isset($when['flag'])) {
            return !empty($state['flags'][$when['flag']]) === !empty($when['is']);
        }
        if (isset($when['metric'])) {
            $value = (int)($attempt->{$when['metric']} ?? 0);
            if (isset($when['atleast'])) {
                return $value >= (int)$when['atleast'];
            }
            if (isset($when['atmost'])) {
                return $value <= (int)$when['atmost'];
            }
            return false;
        }
        if (isset($when['signals'])) {
            return (int)($state['signals'][$when['signals']] ?? 0) >= (int)($when['atleast'] ?? 1);
        }
        return false;
    }

    /**
     * One slide per decision: what was chosen, and where every option led.
     *
     * THE DEBRIEF, IN ONE SHAPE.
     *
     * It used to be four pages of closing advice - lessons learnt, critical decisions,
     * practice points, takeaways - written independently of the scenario and of each
     * other, each saying a version of the same thing, and none of them tied to a decision
     * the learner had actually made. A learner finished a scenario and was handed a
     * general essay about it.
     *
     * This is the replacement, and the shape is the point: one slide per decision, the
     * choice they made at the top, and underneath it every option that was open to them
     * with the paragraph saying where that one would have gone. The lesson is no longer a
     * separate thing to be read after the story - it is the comparison between the road
     * taken and the roads not taken, at the moment it applies.
     *
     * Built from the events, so a slide reflects what this learner did. The options come
     * from the node, so a learner sees all schema::CHOICES of them whichever one they took.
     *
     * @param stdClass $attempt Attempt record.
     * @return array One entry per decision, in the order they were taken.
     */
    public function build_decision_slides(stdClass $attempt): array {
        $slides = [];
        foreach (self::get_events((int)$attempt->id) as $event) {
            $node = $this->get_node($event->nodeid);
            if (!$node || count($node['choices']) < 2) {
                // A beat has one way on: the learner pressed Continue, which is not a
                // decision and does not earn a slide.
                continue;
            }
            $options = [];
            $chosen = null;
            foreach ($node['choices'] as $choice) {
                $ischosen = $choice['id'] === $event->choiceid;
                if ($ischosen) {
                    $chosen = $choice;
                }
                // Derived when the revision predates the field, which is every revision
                // published before v2.3.0. An attempt is bound to the revision it started
                // on and cannot be migrated, so a learner finishing one of those would
                // otherwise meet five slides listing the options with nothing under them -
                // the whole point of the screen, missing, on scenarios that were working
                // the day before the upgrade. Derived from the scenario's own consequence
                // and feedback rather than left blank.
                $note = (string)($choice['outcomenote'] ?? '');
                if (trim($note) === '') {
                    $note = validator::derive_outcome_note(
                        (string)($choice['consequence'] ?? ''),
                        (string)($choice['feedback'] ?? '')
                    );
                }
                $options[] = [
                    'choiceid'    => $choice['id'],
                    'letter'      => $choice['letter'] ?? '',
                    'text'        => $choice['text'],
                    'signal'      => $choice['signal'],
                    'outcomenote' => $note,
                    'chosen'      => $ischosen,
                    'principle'   => $this->principle_title($choice['principleid']),
                ];
            }
            if ($chosen === null) {
                // The event names a choice this node no longer has, which happens when an
                // attempt outlives the revision it was taken against. Skipped rather than
                // shown with nothing marked: a slide that cannot say what was chosen is
                // the one thing this screen exists to say.
                continue;
            }
            $slides[] = [
                'seq'        => count($slides) + 1,
                'nodeid'     => $node['id'],
                'nodetitle'  => $node['title'] !== '' ? $node['title'] : $node['id'],
                'challenge'  => (string)($node['challenge'] ?? ''),
                'choiceid'   => $chosen['id'],
                'choicetext' => $chosen['text'],
                'signal'     => $chosen['signal'],
                'options'    => $options,
            ];
        }
        return $slides;
    }

    /**
     * Radar values for the four skills, each normalised into 0.08..1.
     *
     * @param stdClass $attempt Attempt record.
     * @return array skill => float
     */
    public function radar_values(stdClass $attempt): array {
        $state = $this->decode_state($attempt);
        $span = max(1, (int)($state['decisions'] ?? 1)) * schema::MAX_SKILL_DELTA;
        $values = [];
        foreach (schema::skills() as $skill) {
            $raw = max(-$span, min($span, (int)$attempt->{$skill}));
            $values[$skill] = round(max(0.08, min(1.0, ($raw + $span) / (2 * $span))), 4);
        }
        return $values;
    }

    /**
     * Delete an attempt and its events.
     *
     * @param int $attemptid Attempt id.
     * @return void
     */
    public static function delete_attempt(int $attemptid): void {
        global $DB;
        $DB->delete_records('aibranchedscenario_events', ['attemptid' => $attemptid]);
        $DB->delete_records('aibranchedscenario_attempts', ['id' => $attemptid]);
    }

    /**
     * Aggregate a user's attempts into the single grade the gradebook stores.
     *
     * @param stdClass $scenario Activity instance record.
     * @param int $userid User id.
     * @return float|null Percentage, or null when there is nothing to grade.
     */
    public static function aggregate_score(stdClass $scenario, int $userid): ?float {
        // THE GRADE IS THE LADDER, NOT ONE RUNG OF IT.
        //
        // An activity holds three scenarios at rising difficulty. A learner who has only
        // reached the foundation one has not demonstrated competence at the advanced one,
        // and a grade that reported their foundation score as the activity's mark would
        // say they had. The mean across all schema::TIERS rungs, counting a rung they have
        // not reached as nought, is the honest number: only somebody who climbs the whole
        // ladder can score well on it, which is what "competent" is supposed to mean.
        //
        // The grade METHOD - last, first, highest, average - still decides which of a
        // learner's attempts at one rung counts. It was never about the ladder.
        $total = 0.0;
        $any = false;
        foreach (array_keys(schema::tiers()) as $tier) {
            $rung = self::tier_score($scenario, $userid, $tier);
            if ($rung !== null) {
                $any = true;
                $total += $rung;
            }
        }
        return $any ? $total / schema::TIERS : null;
    }

    /**
     * The learner's best score at one rung, or null when they have not finished it.
     *
     * @param stdClass $scenario Activity instance.
     * @param int $userid The learner.
     * @param int $tier Which rung.
     * @return float|null
     */
    public static function best_score(stdClass $scenario, int $userid, int $tier = 1): ?float {
        global $DB;
        $best = $DB->get_field_select(
            'aibranchedscenario_attempts',
            'MAX(score)',
            'scenarioid = :sid AND userid = :uid AND tier = :tier AND status = :status
                AND score IS NOT NULL',
            ['sid' => $scenario->id, 'uid' => $userid, 'tier' => $tier,
                'status' => self::STATUS_FINISHED]
        );
        return $best === null || $best === false ? null : (float)$best;
    }

    /**
     * The score one rung contributes, under the activity's grade method.
     *
     * @param stdClass $scenario Activity instance.
     * @param int $userid The learner.
     * @param int $tier Which rung.
     * @return float|null Null when the learner has not finished this rung.
     */
    public static function tier_score(stdClass $scenario, int $userid, int $tier): ?float {
        global $DB;
        $attempts = $DB->get_records_select(
            'aibranchedscenario_attempts',
            'scenarioid = :sid AND userid = :uid AND tier = :tier AND status = :status
                AND score IS NOT NULL',
            ['sid' => $scenario->id, 'uid' => $userid, 'tier' => $tier,
                'status' => self::STATUS_FINISHED],
            'attemptno ASC'
        );
        if (!$attempts) {
            return null;
        }
        $scores = array_map(
            function ($attempt) {
                return (float)$attempt->score;
            },
            $attempts
        );
        switch ($scenario->grademethod) {
            case 'first':
                return reset($scores);
            case 'highest':
                return max($scores);
            case 'average':
                return array_sum($scores) / count($scores);
            case 'last':
            default:
                return end($scores);
        }
    }

    /**
     * Context helper.
     *
     * @param stdClass $cm Course module record or cm_info.
     * @return context_module
     */
    public static function context($cm): context_module {
        return context_module::instance($cm->id);
    }
}
