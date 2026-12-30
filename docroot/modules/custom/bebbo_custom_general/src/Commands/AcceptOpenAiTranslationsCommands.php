<?php

namespace Drupal\bebbo_custom_general\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\node\NodeInterface;
use Drupal\tmgmt\JobItemInterface;
use Drush\Commands\DrushCommands;
use Psr\Log\LoggerInterface;

/**
 * Drush command to accept OpenAI ws-sm job items waiting for review.
 */
class AcceptOpenAiTranslationsCommands extends DrushCommands {

  /**
   * The only site this command may run on.
   */
  const SITE_PATH = 'sites/somoa';

  /**
   * Target language of the job items to process.
   */
  const TARGET_LANGCODE = 'ws-sm';

  /**
   * Translator of the job items to process.
   */
  const TRANSLATOR = 'open_ai';

  /**
   * Language whose published state decides the target's moderation state.
   */
  const FILTER_LANGCODE = 'ws-en';

  /**
   * Moderation state when the node's FILTER_LANGCODE translation is published.
   */
  const NEW_STATE = 'published';

  /**
   * Moderation state for all other translations.
   */
  const DRAFT_STATE = 'draft';

  /**
   * Number of job items loaded at a time.
   */
  const CHUNK_SIZE = 50;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The account switcher.
   *
   * @var \Drupal\Core\Session\AccountSwitcherInterface
   */
  protected AccountSwitcherInterface $accountSwitcher;

  /**
   * The current site path, e.g. sites/somoa.
   *
   * @var string
   */
  protected string $sitePath;

  /**
   * The bebbo_custom_general logger channel, kept in "Recent log messages".
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $channel;

  /**
   * Constructs an AcceptOpenAiTranslationsCommands object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $account_switcher
   *   The account switcher.
   * @param string $site_path
   *   The current site path.
   * @param \Psr\Log\LoggerInterface $channel
   *   The bebbo_custom_general logger channel.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, AccountSwitcherInterface $account_switcher, string $site_path, LoggerInterface $channel) {
    parent::__construct();
    $this->entityTypeManager = $entity_type_manager;
    $this->accountSwitcher = $account_switcher;
    $this->sitePath = $site_path;
    $this->channel = $channel;
  }

  /**
   * Accepts and publishes OpenAI ws-sm job items waiting for review.
   *
   * One-time process for the Bebbo Pacific site. For each OpenAI job item with
   * target language ws-sm in "needs review", does what the job item review
   * form does when a state is chosen and "Save as completed" is clicked.
   * The state is "Published" only when the node's Samoa-English (ws-en)
   * translation is published; otherwise it is "Draft".
   * Only nodes with no ws-sm translation yet get one; existing ws-sm
   * translations are never changed.
   *
   * Each translation is saved as the Owner of its job, as if that user had
   * clicked "Save as completed": the TMGMT revision patch sets the node and
   * revision author from the current user. Items whose job owner is missing
   * or anonymous are skipped.
   *
   * Items are also skipped, and left in "needs review", when the node's ws-sm
   * translation already exists (in any state, in the default or a pending
   * revision), or when the node has more than one item in "needs review".
   * An item that fails is logged and the run goes on with the next one.
   * Skipped and failed items are also written to the
   * bebbo_custom_general log channel.
   *
   * @param array $options
   *   Command options.
   *
   * @command bebbo:accept-openai-ws-sm
   * @option execute Really accept and publish. Without it, only lists items.
   * @usage drush -l bebbopacific.app bebbo:accept-openai-ws-sm
   *   Dry run: list the job items that would be accepted.
   * @usage drush -l bebbopacific.app bebbo:accept-openai-ws-sm --execute
   *   Accept the job items; publish those published in ws-en, others draft.
   */
  public function accept(array $options = ['execute' => FALSE]): int {
    if ($this->sitePath !== self::SITE_PATH) {
      $this->logger()->error(dt('This command runs on the Bebbo Pacific site (@path) only. Pass its URI with -l.', ['@path' => self::SITE_PATH]));
      return self::EXIT_FAILURE;
    }

    $dry_run = !$options['execute'];
    $item_ids = $this->getItemIds();
    $this->logger()->notice(dt('@count @translator/@lang job item(s) in "needs review". Dry run: @dry', [
      '@count' => count($item_ids),
      '@translator' => self::TRANSLATOR,
      '@lang' => self::TARGET_LANGCODE,
      '@dry' => $dry_run ? 'YES' : 'NO',
    ]));

    $duplicate_nids = $this->getDuplicateNodeIds($item_ids);
    $item_storage = $this->entityTypeManager->getStorage('tmgmt_job_item');
    $node_storage = $this->entityTypeManager->getStorage('node');
    $done = $skipped = $failed = 0;

    foreach (array_chunk($item_ids, self::CHUNK_SIZE) as $chunk) {
      foreach ($item_storage->loadMultiple($chunk) as $item) {
        /** @var \Drupal\tmgmt\JobItemInterface $item */
        $nid = $item->getItemId();
        $label = "item {$item->id()} (job {$item->getJobId()}, node $nid)";

        $node = $node_storage->load($nid);
        if (!$node) {
          $this->logSkip($label, 'node not found');
          $skipped++;
          continue;
        }
        if (isset($duplicate_nids[$nid])) {
          $this->logSkip($label, 'the node has more than one ' . self::TARGET_LANGCODE . ' item in "needs review"');
          $skipped++;
          continue;
        }
        if ($this->hasTargetTranslation($node)) {
          $this->logSkip($label, 'the node already has a ' . self::TARGET_LANGCODE . ' translation');
          $skipped++;
          continue;
        }
        $owner = $item->getJob()->getOwner();
        if (!$owner || $owner->isAnonymous()) {
          $this->logSkip($label, 'job owner missing or anonymous');
          $skipped++;
          continue;
        }
        $label .= " as user {$owner->id()} ({$owner->getAccountName()})";
        $state = $this->hasPublishedTranslation($node, self::FILTER_LANGCODE) ? self::NEW_STATE : self::DRAFT_STATE;
        $label .= ", state '$state'";
        if ($dry_run) {
          $this->logger()->notice("WOULD ACCEPT $label");
          $done++;
          continue;
        }

        $this->accountSwitcher->switchTo($owner);
        try {
          // Same key the review form sets when a state is picked.
          $item->updateData(['#moderation_state'], [$state], TRUE);
          $accepted = $item->acceptTranslation();
          $error = $accepted ? '' : $this->getErrorMessages($item);
        }
        catch (\Throwable $e) {
          // The item stays in "needs review"; #moderation_state was only set
          // in memory, as updateData() does not save the item. An \Exception
          // in the node save is rolled back; a PHP \Error is not, so check
          // the node of a failed item.
          $accepted = FALSE;
          $error = get_class($e) . ': ' . $e->getMessage();
        }
        finally {
          $this->accountSwitcher->switchBack();
        }
        if ($accepted) {
          $this->logger()->notice("ACCEPTED $label");
          $done++;
        }
        else {
          $message = "FAILED $label: $error";
          $this->logger()->error($message);
          $this->channel->error('accept-openai-ws-sm: @message', ['@message' => $message]);
          $failed++;
        }
      }
      $item_storage->resetCache($chunk);
      $node_storage->resetCache();
    }

    $this->logger()->notice(dt('Done: @done, skipped: @skipped, failed: @failed', [
      '@done' => $done,
      '@skipped' => $skipped,
      '@failed' => $failed,
    ]));
    return $failed ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Returns the ids of the job items to process.
   *
   * @return int[]
   *   OpenAI ws-sm node job items in "needs review", oldest first.
   */
  protected function getItemIds(): array {
    $job_ids = $this->entityTypeManager->getStorage('tmgmt_job')->getQuery()
      ->accessCheck(FALSE)
      ->condition('target_language', self::TARGET_LANGCODE)
      ->condition('translator', self::TRANSLATOR)
      ->execute();
    if (!$job_ids) {
      return [];
    }
    return array_values($this->entityTypeManager->getStorage('tmgmt_job_item')->getQuery()
      ->accessCheck(FALSE)
      ->condition('tjid', $job_ids, 'IN')
      ->condition('state', JobItemInterface::STATE_REVIEW)
      ->condition('item_type', 'node')
      ->sort('tjiid')
      ->execute());
  }

  /**
   * Returns the nodes that have more than one item to process.
   *
   * @param int[] $item_ids
   *   The ids of the job items to process.
   *
   * @return array
   *   Node ids as keys.
   */
  protected function getDuplicateNodeIds(array $item_ids): array {
    if (!$item_ids) {
      return [];
    }
    $rows = $this->entityTypeManager->getStorage('tmgmt_job_item')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('tjiid', $item_ids, 'IN')
      ->groupBy('item_id')
      ->aggregate('tjiid', 'COUNT')
      ->conditionAggregate('tjiid', 'COUNT', 1, '>')
      ->execute();
    return array_fill_keys(array_column($rows, 'item_id'), TRUE);
  }

  /**
   * Checks whether the node has a TARGET_LANGCODE translation.
   *
   * Checks the latest revision as well as the default one, so a translation
   * that exists only in a pending (draft) revision is found too. TMGMT saves
   * on the default revision, which would overwrite that pending translation.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node, in its default revision.
   *
   * @return bool
   *   TRUE if the default or the latest revision has the translation.
   */
  protected function hasTargetTranslation(NodeInterface $node): bool {
    if ($node->hasTranslation(self::TARGET_LANGCODE)) {
      return TRUE;
    }
    /** @var \Drupal\node\NodeStorageInterface $node_storage */
    $node_storage = $this->entityTypeManager->getStorage('node');
    $latest_id = $node_storage->getLatestRevisionId($node->id());
    if (!$latest_id || $latest_id == $node->getRevisionId()) {
      return FALSE;
    }
    $latest = $node_storage->loadRevision($latest_id);
    return $latest instanceof NodeInterface && $latest->hasTranslation(self::TARGET_LANGCODE);
  }

  /**
   * Checks whether a translation of the node is published.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node, in its default revision.
   * @param string $langcode
   *   The language of the translation.
   *
   * @return bool
   *   TRUE if the translation exists and is published.
   */
  protected function hasPublishedTranslation(NodeInterface $node, string $langcode): bool {
    return $node->hasTranslation($langcode)
      && $node->getTranslation($langcode)->isPublished();
  }

  /**
   * Returns the error messages TMGMT added to a job item during this run.
   *
   * TMGMT dates messages with the request time, which under drush is the
   * time the command started, so this uses getMessagesSince() as the job
   * item review form does.
   *
   * @param \Drupal\tmgmt\JobItemInterface $item
   *   The job item.
   *
   * @return string
   *   The messages, or a hint to see the job item when there are none.
   */
  protected function getErrorMessages(JobItemInterface $item): string {
    $messages = [];
    foreach ($item->getMessagesSince() as $message) {
      if ($message->getType() === 'error') {
        $messages[] = strip_tags((string) $message->getMessage());
      }
    }
    return $messages ? implode(' | ', $messages) : "see the job item's messages";
  }

  /**
   * Logs a skipped item to drush and to the log channel.
   *
   * @param string $label
   *   The item label.
   * @param string $reason
   *   Why it was skipped.
   */
  protected function logSkip(string $label, string $reason): void {
    $message = "SKIP $label: $reason";
    $this->logger()->warning($message);
    $this->channel->warning('accept-openai-ws-sm: @message', ['@message' => $message]);
  }

}
