<?php

declare(strict_types=1);

namespace Reach\Training;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\CallAttempts\ResponsivenessScorer;
use Reach\Geocoding\Coordinates;
use Unity\Members\Availability;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\PreferredContact;
use Unity\Members\ResponderCertification;

/**
 * The made-up intergroup a trainee practises on: 12th steppers to search
 * for, telephone responders to ring, and the places they live.
 *
 * A read-only {@see MemberRepository}, so the code that serves real members
 * (the nearest-members resolver, the responders list) serves these unchanged.
 * Nothing here is stored anywhere: it is the same for every trainee, every
 * time, and cannot collide with a real record. Writes are refused.
 *
 * <b>Built to cover the search.</b> The find page asks for a place, any of
 * three genders, and a distance of 1, 2, 5 or 10 km. Measured from central
 * Bristol (BS1), seven 12th steppers sit inside each of those steps, one for
 * each combination of genders they accept (M, F, N, MF, MN, FN, MFN), so
 * every choice of filter and distance has someone to find, both preferred
 * and not. Across them every availability, both transport answers, each way
 * of being rung (mobile only, both numbers preferring either) and each
 * responsiveness badge appears. Beyond those: two who cover two areas each,
 * one who accepts nobody, one with only a landline, and three further than
 * 10 km, whom the find page never shows.
 *
 * The coordinates are postcodes.io's, so the distances shown are true ones,
 * and {@see TrainingGeocoder} answers for these places without asking it.
 *
 * Names are a first name and an initial and no two are the same. Numbers are
 * from the ranges Ofcom keeps for drama: 07700 900000–900999 for mobiles and
 * 0117 496 0000–0999 for Bristol landlines. None of them rings anybody.
 */
final class TrainingDirectory implements MemberRepository
{
    /**
     * The first id given out. Far above any WordPress post id a site will
     * reach, so a training id is never mistaken for a real member's.
     */
    public const FIRST_ID = 990_000_001;

    /** Where the search data is centred, for telling the trainee. */
    public const CENTRE = 'BS1';

    private const M = 'accepts-male';
    private const F = 'accepts-female';
    private const N = 'accepts-non-binary';

    private const REACHED = ResponsivenessScorer::BADGE_REACHED;
    private const QUIET = ResponsivenessScorer::BADGE_QUIET;
    private const BAD = ResponsivenessScorer::BADGE_BAD_NUMBER;

    /**
     * Every place a training member lives, with postcodes.io's coordinates.
     * The distance from BS1 is noted beside each.
     */
    private const PLACES = [
        // Within 1 km.
        'BS1 2BL'          => [51.455989, -2.592673],  // 0.3
        'BS1 6EN'          => [51.452462, -2.587878],  // 0.4
        'BS1 4RL'          => [51.448169, -2.595637],  // 0.6
        'BS8 1US'          => [51.455843, -2.601969],  // 0.6
        'BS1 3AF'          => [51.456738, -2.585112],  // 0.7
        'BS1 6RJ'          => [51.446293, -2.589785],  // 0.8
        'BS1 5DZ'          => [51.450208, -2.606615],  // 0.9
        // 1 to 2 km.
        'BS2'              => [51.459888, -2.581936],  // 1.1
        'Cotham'           => [51.464469, -2.596409],  // 1.3
        'Southville'       => [51.443231, -2.605197],  // 1.4
        'Totterdown'       => [51.440773, -2.580950],  // 1.7
        'Bedminster'       => [51.440309, -2.606914],  // 1.7
        'Clifton'          => [51.461830, -2.616368],  // 1.8
        'Windmill Hill'    => [51.437728, -2.583918],  // 1.9
        'Hotwells'         => [51.450907, -2.621071],  // 1.9
        // 2 to 5 km.
        'Ashton Gate'      => [51.440123, -2.616551],  // 2.2
        'Knowle'           => [51.438157, -2.575234],  // 2.1
        'Redland'          => [51.470686, -2.606208],  // 2.1
        'Bishopston'       => [51.475094, -2.600522],  // 2.5
        'St George'        => [51.459251, -2.550987],  // 3.0
        'Henleaze'         => [51.484335, -2.597446],  // 3.5
        'Brislington'      => [51.434142, -2.548095],  // 3.8
        'Horfield'         => [51.490011, -2.579170],  // 4.2
        'Bishopsworth'     => [51.415846, -2.616511],  // 4.5
        'Kingswood'        => [51.447972, -2.528504],  // 4.6
        'Westbury on Trym' => [51.490793, -2.621325],  // 4.6
        // 5 to 10 km.
        'Long Ashton'      => [51.429596, -2.662395],  // 5.4
        'Hanham'           => [51.448812, -2.515361],  // 5.5
        'Fishponds'        => [51.481467, -2.528070],  // 5.5
        'BS15'             => [51.459612, -2.506899],  // 6.1
        'Filton'           => [51.510713, -2.572992],  // 6.6
        'Shirehampton'     => [51.488725, -2.673334],  // 6.8
        'Keynsham'         => [51.416254, -2.498716],  // 7.8
        'Downend'          => [51.490992, -2.494563],  // 8.1
        // Beyond 10 km.
        'Nailsea'          => [51.433303, -2.758342],  // 11.6
        'Portishead'       => [51.485319, -2.768249],  // 12.6
        'Thornbury'        => [51.609417, -2.525958],  // 18.0
    ];

    /**
     * The 12th steppers. Each row: name, area, genders accepted, has
     * transport, availability, mobile, landline, preferred, badge.
     *
     * In each distance step the accepts column runs M, F, N, MF, MN, FN,
     * MFN, and the other columns run on their own cycles (2, 6, 3 and 4
     * rows long) so that no step gets only one kind of answer.
     */
    private const TWELFTH_STEPPERS = [
        // Within 1 km.
        ['Alan B.',    'BS1 2BL',    [self::M],                   true,  ['All'],                 '07700 900001', '',              'Mobile',   null],
        ['Brenda C.',  'BS1 6EN',    [self::F],                   false, ['Day'],                 '07700 900002', '0117 496 0002', 'Mobile',   self::REACHED],
        ['Carl D.',    'BS1 4RL',    [self::N],                   true,  ['Evening'],             '07700 900003', '0117 496 0003', 'Landline', self::QUIET],
        ['Dawn E.',    'BS8 1US',    [self::M, self::F],          false, ['Weekends'],            '07700 900004', '',              'Mobile',   self::BAD],
        ['Eddie F.',   'BS1 3AF',    [self::M, self::N],          true,  ['Day', 'Evening'],      '07700 900005', '0117 496 0005', 'Mobile',   null],
        ['Fiona G.',   'BS1 6RJ',    [self::F, self::N],          false, ['Evening', 'Weekends'], '07700 900006', '0117 496 0006', 'Landline', self::REACHED],
        ['Gary H.',    'BS1 5DZ',    [self::M, self::F, self::N], true,  ['All'],                 '07700 900007', '',              'Mobile',   self::QUIET],
        // 1 to 2 km.
        ['Helen J.',   'BS2',        [self::M],                   false, ['Day'],                 '07700 900008', '0117 496 0008', 'Mobile',   self::BAD],
        ['Ian K.',     'Cotham',     [self::F],                   true,  ['Evening'],             '07700 900009', '0117 496 0009', 'Landline', null],
        ['Jackie L.',  'Southville', [self::N],                   false, ['Weekends'],            '07700 900010', '',              'Mobile',   self::REACHED],
        ['Keith M.',   'Totterdown', [self::M, self::F],          true,  ['Day', 'Evening'],      '07700 900011', '0117 496 0011', 'Mobile',   self::QUIET],
        ['Linda N.',   'Bedminster', [self::M, self::N],          false, ['Evening', 'Weekends'], '07700 900012', '0117 496 0012', 'Landline', self::BAD],
        ['Martin P.',  'Clifton',    [self::F, self::N],          true,  ['All'],                 '07700 900013', '',              'Mobile',   null],
        ['Nicola R.',  'Windmill Hill', [self::M, self::F, self::N], false, ['Day'],              '07700 900014', '0117 496 0014', 'Mobile',   self::REACHED],
        // 2 to 5 km.
        ['Owen S.',    'Redland',    [self::M],                   true,  ['Evening'],             '07700 900015', '0117 496 0015', 'Landline', self::QUIET],
        ['Pauline T.', 'Bishopston', [self::F],                   false, ['Weekends'],            '07700 900016', '',              'Mobile',   self::BAD],
        ['Quentin W.', 'St George',  [self::N],                   true,  ['Day', 'Evening'],      '07700 900017', '0117 496 0017', 'Mobile',   null],
        ['Rachel A.',  'Henleaze',   [self::M, self::F],          false, ['Evening', 'Weekends'], '07700 900018', '0117 496 0018', 'Landline', self::REACHED],
        ['Steve B.',   'Brislington', [self::M, self::N],         true,  ['All'],                 '07700 900019', '',              'Mobile',   self::QUIET],
        ['Tina C.',    'Horfield',   [self::F, self::N],          false, ['Day'],                 '07700 900020', '0117 496 0020', 'Mobile',   self::BAD],
        ['Victor D.',  'Westbury on Trym', [self::M, self::F, self::N], true, ['Evening'],         '07700 900021', '0117 496 0021', 'Landline', null],
        // 5 to 10 km.
        ['Wendy E.',   'Long Ashton', [self::M],                  false, ['Weekends'],            '07700 900022', '',              'Mobile',   self::REACHED],
        ['Yusuf F.',   'Fishponds',  [self::F],                   true,  ['Day', 'Evening'],      '07700 900023', '0117 496 0023', 'Mobile',   self::QUIET],
        ['Zoe G.',     'BS15',       [self::N],                   false, ['Evening', 'Weekends'], '07700 900024', '0117 496 0024', 'Landline', self::BAD],
        ['Adrian H.',  'Filton',     [self::M, self::F],          true,  ['All'],                 '07700 900025', '',              'Mobile',   null],
        ['Bev J.',     'Shirehampton', [self::M, self::N],        false, ['Day'],                 '07700 900026', '0117 496 0026', 'Mobile',   self::REACHED],
        ['Colin K.',   'Keynsham',   [self::F, self::N],          true,  ['Evening'],             '07700 900027', '0117 496 0027', 'Landline', self::QUIET],
        ['Denise L.',  'Downend',    [self::M, self::F, self::N], false, ['Weekends'],            '07700 900028', '',              'Mobile',   self::BAD],
        // Two areas each: found by whichever is nearer the search.
        ['Ellie M.',   'Kingswood|Hanham', [self::F],             true,  ['Day', 'Evening'],      '07700 900029', '',              'Mobile',   null],
        ['Frank N.',   'Hotwells|Ashton Gate', [self::M],         false, ['All'],                 '07700 900030', '0117 496 0030', 'Mobile',   null],
        // Accepts nobody, so never preferred under a gender filter.
        ['Gemma P.',   'Knowle',     [],                          true,  ['Evening'],             '07700 900031', '',              'Mobile',   null],
        // A landline and no mobile: nothing to text.
        ['Harry R.',   'Bishopsworth', [self::M, self::F],        false, ['Day'],                 '',             '0117 496 0032', 'Landline', null],
        // Further than the find page's 10 km.
        ['Isla S.',    'Nailsea',    [self::F],                   true,  ['All'],                 '07700 900033', '',              'Mobile',   null],
        ['Jim T.',     'Portishead', [self::M, self::F, self::N], false, ['Weekends'],            '07700 900034', '',              'Mobile',   null],
        ['Kath W.',    'Thornbury',  [self::N],                   true,  ['Evening'],             '07700 900035', '',              'Mobile',   null],
    ];

    /**
     * The telephone responders. Each row: name, certification, mobile,
     * landline, preferred. Mostly certified, as a real list is, with one of
     * each earlier stage and one suspended. Only the certified are put on
     * the rota.
     */
    private const RESPONDERS = [
        ['Liam A.',   'Certified',   '07700 900101', '',              'Mobile'],
        ['Maggie B.', 'Certified',   '07700 900102', '0117 496 0102', 'Landline'],
        ['Neil C.',   'Certified',   '07700 900103', '',              'Mobile'],
        ['Olive D.',  'Certified',   '07700 900104', '0117 496 0104', 'Mobile'],
        ['Pete E.',   'Certified',   '07700 900105', '',              'Mobile'],
        ['Rosie F.',  'Certified',   '07700 900106', '',              'Mobile'],
        ['Sam G.',    'Certified',   '07700 900107', '0117 496 0107', 'Landline'],
        ['Tess H.',   'Certified',   '07700 900108', '',              'Mobile'],
        ['Uma J.',    'Certified',   '07700 900109', '',              'Mobile'],
        ['Vince K.',  'Certified',   '07700 900110', '',              'Mobile'],
        ['Wanda L.',  'Certified',   '07700 900111', '0117 496 0111', 'Mobile'],
        ['Xavier M.', 'Certified',   '07700 900112', '',              'Mobile'],
        ['Yvonne N.', 'Certified',   '07700 900113', '',              'Mobile'],
        ['Zack P.',   'Certified',   '07700 900114', '',              'Mobile'],
        ['Fred B.',   'Certified',   '07700 900115', '',              'Mobile'],
        ['Annie R.',  'In Training', '07700 900116', '',              'Mobile'],
        ['Ben S.',    'In Training', '07700 900117', '',              'Mobile'],
        ['Chloe T.',  'Pending',     '07700 900118', '',              'Mobile'],
        ['Dev W.',    'Applied',     '07700 900119', '',              'Mobile'],
        ['Erin A.',   'Suspended',   '07700 900120', '',              'Mobile'],
    ];

    /** @var array<int, TrainingMember>|null By id, built on first use. */
    private ?array $members = null;

    /** @var array<int, string> Badge by member id. */
    private array $badges = [];

    public function findById(int $id): ?Member
    {
        return $this->members()[$id] ?? null;
    }

    /** Nobody signs in as a training member. */
    public function findByEmail(string $email): ?Member
    {
        return null;
    }

    public function findByValue(string $key, string $value): ?Member
    {
        return null;
    }

    /**
     * Everybody: the 12th steppers, then the responders. Query arguments are
     * WordPress's, and nothing here is a post, so they are ignored.
     *
     * @param array<string, mixed> $args
     * @return list<Member>
     */
    public function findAll(array $args = []): array
    {
        return array_values($this->members());
    }

    /** @return list<Member> */
    public function findTelephoneResponders(): array
    {
        return array_values(array_filter(
            $this->members(),
            static fn (TrainingMember $member): bool => $member->isTelephoneResponder(),
        ));
    }

    /**
     * The responders who are put on the training rota.
     *
     * @return list<Member>
     */
    public function rotaResponders(): array
    {
        return array_values(array_filter(
            $this->findTelephoneResponders(),
            static fn (Member $member): bool => $member->getResponderCertification()->isCertified(),
        ));
    }

    /** @param array<string, mixed> $args */
    public function count(array $args = []): int
    {
        return count($this->members());
    }

    public function create(string $anonymousName): int
    {
        return 0;
    }

    public function save(Member $member): bool
    {
        return false;
    }

    public function delete(int $id): bool
    {
        return false;
    }

    public function update(Member $member): bool
    {
        return false;
    }

    /**
     * The responsiveness badge a member shows on the find page, in place of
     * one scored from recorded call attempts. Null for none.
     */
    public function badgeFor(int $id): ?string
    {
        $this->members();

        return $this->badges[$id] ?? null;
    }

    /**
     * Where each training area is.
     *
     * @return array<string, Coordinates>
     */
    public static function places(): array
    {
        $places = [];
        foreach (self::PLACES as $name => [$latitude, $longitude]) {
            $places[$name] = new Coordinates($latitude, $longitude);
        }

        return $places;
    }

    /** @return array<int, TrainingMember> */
    private function members(): array
    {
        if ($this->members !== null) {
            return $this->members;
        }

        $members = [];
        $id = self::FIRST_ID;

        foreach (self::TWELFTH_STEPPERS as [$name, $area, $accepts, $transport, $times, $mobile, $landline, $preferred, $badge]) {
            $members[$id] = new TrainingMember(
                id: $id,
                anonymousName: $name,
                twelfthStepper: true,
                area: $area,
                accepts: $accepts,
                mobileNumber: $mobile,
                landlineNumber: $landline,
                preferredContact: PreferredContact::from($preferred),
                hasTransport: $transport,
                availability: Availability::fromAcfValue($times),
            );
            if ($badge !== null) {
                $this->badges[$id] = $badge;
            }
            $id++;
        }

        foreach (self::RESPONDERS as [$name, $certification, $mobile, $landline, $preferred]) {
            $members[$id] = new TrainingMember(
                id: $id,
                anonymousName: $name,
                telephoneResponder: true,
                certification: ResponderCertification::from($certification),
                mobileNumber: $mobile,
                landlineNumber: $landline,
                preferredContact: PreferredContact::from($preferred),
            );
            $id++;
        }

        return $this->members = $members;
    }
}
