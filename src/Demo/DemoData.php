<?php

namespace App\Demo;

use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\Proposal;
use App\Enum\MemoryType;
use App\Enum\ProposalKind;
use App\Learn\Reconciliation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fictional memories and proposals of an online shop, flagged with "demo" so they can be removed in one go.
 */
final class DemoData
{
    public const PROJECT = 'acme-shop';

    /**
     * [text, type, files, agent].
     */
    private const MEMORIES = [
        ['The discount cap lives in DiscountPolicy::MAX_RATE so that marketing can change it without touching the calculator.', MemoryType::Decision, ['src/Pricing/DiscountPolicy.php'], 'claude-code'],
        ['Applying the loyalty bonus after the cap let gold customers reach 12 %: DiscountCalculator always caps last.', MemoryType::Learning, ['src/Pricing/DiscountCalculator.php', 'src/Customer/LoyaltyTier.php'], 'claude-code'],
        ['Every money amount is an integer number of cents wrapped in the Money value object, never a float.', MemoryType::Convention, ['src/Pricing/Money.php', 'src/Return/RefundService.php'], 'codex'],
        ['Approval requests expire through a delayed Messenger message handled by ApprovalExpiryHandler, not through a cron job.', MemoryType::Fact, ['src/Order/ApprovalExpiryHandler.php', 'src/Order/OrderApproval.php'], 'claude-code'],
        ['OrderApprovalTest covers the €500 edge case (exactly €500 needs no approval): run it after any change to OrderApproval.', MemoryType::Learning, ['tests/Order/OrderApprovalTest.php', 'src/Order/OrderApproval.php'], 'cursor'],
        ['Error messages shown to customers stay short and never mention internal codes.', MemoryType::Preference, [], null],
        ['Refunds go back to the original payment method only: store credit was ruled out for accounting reasons.', MemoryType::Decision, ['src/Return/RefundService.php'], 'codex'],
        ['Prices are stored in cents to avoid float rounding errors.', MemoryType::Fact, ['src/Pricing/Money.php'], 'cursor'],
        ['The total discount on an order never exceeds 10 % of its subtotal, whatever the combination of promo code and loyalty bonus.', MemoryType::Convention, ['src/Pricing/DiscountPolicy.php', 'src/Pricing/DiscountCalculator.php'], null],
        ['An order carries one promo code at most: entering a second code replaces the first one.', MemoryType::Convention, ['src/Pricing/DiscountCalculator.php', 'src/Pricing/PromoCode.php'], null],
        ['An order over €500, taxes included, waits for the approval of a manager of the customer\'s company.', MemoryType::Convention, ['src/Order/OrderApproval.php', 'src/Order/OrderController.php'], null],
        ['An approval request expires after 48 hours: the order is cancelled, nothing is charged and the customer is told by email.', MemoryType::Convention, ['src/Order/ApprovalExpiryHandler.php', 'src/Notification/ApprovalMailer.php'], 'claude-code'],
        ['An item can be returned within 30 days of delivery, except final sale items.', MemoryType::Convention, ['src/Return/ReturnPolicy.php'], null],
        ['A returned item is refunded within 14 days of reception, at the price the customer actually paid.', MemoryType::Convention, ['src/Return/RefundService.php', 'src/Payment/PaymentGateway.php'], 'claude-code'],
    ];

    private const REFUND_METHOD = 6;
    private const MONEY_OBJECT = 2;
    private const PRICES_IN_CENTS = 7;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function createProject(): Project
    {
        $project = new Project(self::PROJECT, 'Acme Shop', '');
        $project->setRepository('github.com/acme/shop');
        $this->entityManager->persist($project);
        $this->entityManager->flush();

        return $project;
    }

    /**
     * @return array{memories: int, proposals: int}
     */
    public function load(Project $project): array
    {
        $this->clear($project);

        $memories = [];
        foreach (self::MEMORIES as [$text, $type, $files, $agent]) {
            $memory = new Memory($text, $type, 'demo', $agent, metadata: ['demo' => true]);
            $memory->addProject($project);
            $memory->setFiles($files);
            $this->entityManager->persist($memory);
            $memories[] = $memory;
        }
        $this->entityManager->flush();

        $proposals = [
            new Proposal($project, ProposalKind::Learning, [
                'lesson' => 'Customers may choose store credit instead of the original payment method: accounting accepts it since credit notes are issued.',
                'evidence' => 'Accounting signed off on store credit now that a credit note is issued for each refund.',
                'type' => MemoryType::Decision->value,
                'score' => 7.4,
                'axes' => ['durability' => 8, 'reuse' => 7, 'project_fit' => 8, 'risk' => 6],
                'files' => ['src/Return/RefundService.php'],
                'adr' => [],
                'reconciliation' => Reconciliation::SUPERSEDES,
                'target_id' => $memories[self::REFUND_METHOD]->getId(),
                'target_text' => $memories[self::REFUND_METHOD]->getText(),
                'reason' => 'The memory rules store credit out; the review says accounting now accepts it.',
                'source' => ['kind' => 'review', 'label' => 'PR #42 · Store credit'],
                'demo' => true,
            ]),
            new Proposal($project, ProposalKind::Duplicate, [
                'a_id' => $memories[self::MONEY_OBJECT]->getId(),
                'a_text' => $memories[self::MONEY_OBJECT]->getText(),
                'b_id' => $memories[self::PRICES_IN_CENTS]->getId(),
                'b_text' => $memories[self::PRICES_IN_CENTS]->getText(),
                'reason' => 'Both say that money amounts are stored as integer cents; the first one also names the Money value object.',
                'demo' => true,
            ]),
        ];
        foreach ($proposals as $proposal) {
            $this->entityManager->persist($proposal);
        }
        $this->entityManager->flush();

        return ['memories' => \count($memories), 'proposals' => \count($proposals)];
    }

    public function clear(Project $project): int
    {
        $memories = $this->entityManager->createQuery('SELECT m FROM App\Entity\Memory m JOIN m.projects p WHERE p = :project')
            ->setParameter('project', $project)
            ->getResult();
        $demo = [
            ...array_filter($memories, static fn (Memory $memory): bool => $memory->getMetadata()['demo'] ?? false),
            ...array_filter($this->entityManager->getRepository(Proposal::class)->findBy(['project' => $project]), static fn (Proposal $proposal): bool => $proposal->getPayload()['demo'] ?? false),
        ];
        array_walk($demo, $this->entityManager->remove(...));
        $this->entityManager->flush();

        return \count($demo);
    }
}
