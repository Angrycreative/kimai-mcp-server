<?php

declare(strict_types=1);

/*
 * This file is part of the McpServerBundle for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\McpServerBundle\Tests\Tool;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Repository\ActivityRepository;
use App\Repository\CustomerRepository;
use App\Repository\ProjectRepository;
use App\Repository\TimesheetRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManager;
use KimaiPlugin\McpServerBundle\Category\DefaultTimeCategoryProvider;
use KimaiPlugin\McpServerBundle\Category\TimeCategories;
use KimaiPlugin\McpServerBundle\Category\TimeCategoryProviderInterface;
use KimaiPlugin\McpServerBundle\Support\TimesheetScope;
use KimaiPlugin\McpServerBundle\Support\TimeSummary;
use KimaiPlugin\McpServerBundle\Tests\Kimai;
use KimaiPlugin\McpServerBundle\Tool\AbsenceTool;
use PHPUnit\Framework\TestCase;

/**
 * absence over Kimai's own schema in SQLite: "Other leave" on a Monday and the Friday of the same week, and a half
 * day of sick leave on the Wednesday. The first and last date span the whole week, so the days themselves must come
 * back too, or two days off read as a week off.
 */
class AbsenceToolTest extends TestCase
{
    private EntityManager $em;
    private User $user;
    private Project $absence;

    protected function setUp(): void
    {
        $this->em = Kimai::entityManager();

        $user = new User();
        $user->setUserIdentifier('anna');
        $user->setEmail('anna@example.com');
        $user->setPassword('x');
        $user->setTimezone('Europe/Stockholm');
        $user->setRoles(['ROLE_USER']);
        $user->setEnabled(true);
        $this->em->persist($user);
        $this->user = $user;

        $customer = new Customer('ACME');
        $customer->setCountry('SE');
        $customer->setCurrency('SEK');
        $customer->setTimezone('Europe/Stockholm');
        $this->em->persist($customer);
        $this->absence = $this->project('Absence', $customer);
        $otherLeave = $this->activity('Other leave', $this->absence);
        $sickLeave = $this->activity('Sick leave', $this->absence);

        $this->entry($otherLeave, '2026-12-11', 8);
        $this->entry($otherLeave, '2026-12-07', 8);
        $this->entry($sickLeave, '2026-12-09', 4);
        $this->em->flush();
    }

    private function project(string $name, Customer $customer): Project
    {
        $project = new Project();
        $project->setName($name);
        $project->setCustomer($customer);
        $this->em->persist($project);

        return $project;
    }

    private function activity(string $name, Project $project): Activity
    {
        $activity = new Activity();
        $activity->setName($name);
        $activity->setProject($project);
        $this->em->persist($activity);

        return $activity;
    }

    private function entry(Activity $activity, string $day, int $hours): void
    {
        $entry = new Timesheet();
        $entry->setUser($this->user);
        $entry->setProject($this->absence);
        $entry->setActivity($activity);
        $entry->setBegin(new \DateTime($day . ' 08:00', new \DateTimeZone('Europe/Stockholm')));
        $entry->setEnd((new \DateTime($day . ' 08:00', new \DateTimeZone('Europe/Stockholm')))->modify('+' . $hours . ' hours'));
        $entry->setDuration($hours * 3600);
        $this->em->persist($entry);
    }

    /**
     * @return array<string, array<string, mixed>> the person's absence types, by name
     */
    private function types(): array
    {
        $auth = Kimai::auth($this->user, ['ROLE_USER' => ['view_own_timesheet']]);
        /** @var TimesheetRepository $timesheets */
        $timesheets = $this->em->getRepository(Timesheet::class);
        /** @var CustomerRepository $customers */
        $customers = $this->em->getRepository(Customer::class);
        /** @var ProjectRepository $projects */
        $projects = $this->em->getRepository(Project::class);
        /** @var ActivityRepository $activities */
        $activities = $this->em->getRepository(Activity::class);
        /** @var UserRepository $users */
        $users = $this->em->getRepository(User::class);
        $scope = new TimesheetScope($timesheets, $customers, $projects, $activities, $users, $auth);

        $absenceId = (int) $this->absence->getId();
        $categories = $this->createMock(TimeCategoryProviderInterface::class);
        $categories->method('getCategories')->willReturn(['work' => 'Work', TimeCategoryProviderInterface::ABSENCE => 'Absence']);
        $categories->method('categoryFor')->willReturnCallback(static fn (?int $project): string => $project === $absenceId ? TimeCategoryProviderInterface::ABSENCE : 'work');
        $categories->method('getAbsenceProjectIds')->willReturn([$absenceId]);
        $time = new TimeCategories([$categories], (new \ReflectionClass(DefaultTimeCategoryProvider::class))->newInstanceWithoutConstructor());

        $tool = new AbsenceTool($scope, new TimeSummary($scope, $time), $time);
        $result = $tool->call(['from' => '2026-12-07', 'to' => '2026-12-13'], $this->user);

        $this->assertCount(1, $result['people']);
        $this->assertSame(20.0, $result['total_hours']);

        $types = [];
        foreach ($result['people'][0]['types'] as $type) {
            $types[$type['type']] = $type;
        }

        return $types;
    }

    public function testTwoDaysOffAWeekApartComeBackAsTwoDaysNotAWeek(): void
    {
        $other = $this->types()['Other leave'];

        $this->assertSame(16.0, $other['hours']);
        $this->assertSame(2, $other['days']);
        $this->assertSame('2026-12-07', $other['first_date']);
        $this->assertSame('2026-12-11', $other['last_date']);
        $this->assertSame([
            ['date' => '2026-12-07', 'hours' => 8.0],
            ['date' => '2026-12-11', 'hours' => 8.0],
        ], $other['dates']);
    }

    public function testEachTypeKeepsItsOwnDays(): void
    {
        $sick = $this->types()['Sick leave'];

        $this->assertSame([['date' => '2026-12-09', 'hours' => 4.0]], $sick['dates']);
    }
}
