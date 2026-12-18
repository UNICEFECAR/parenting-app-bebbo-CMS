<?php

namespace Drupal\bebbo_custom_general\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\tmgmt\JobItemInterface;
use Drush\Commands\DrushCommands;

/**
 * Drush command to accept and publish existing OpenAI ws-sm translations.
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
   * Moderation state the translations are saved in.
   */
  const NEW_STATE = 'published';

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
   * Constructs an AcceptOpenAiTranslationsCommands object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $account_switcher
   *   The account switcher.
   * @param string $site_path
   *   The current site path.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, AccountSwitcherInterface $account_switcher, string $site_path) {
    parent::__construct();
    $this->entityTypeManager = $entity_type_manager;
    $this->accountSwitcher = $account_switcher;
    $this->sitePath = $site_path;
  }

  /**
   * Accepts and publishes OpenAI ws-sm job items waiting for review.
   *
   * One-time process for the Bebbo Pacific site. For each OpenAI job item with
   * target language ws-sm in "needs review", does what the job item review
   * form does when "Published" is chosen and "Save as completed" is clicked.
   * New translations are not affected.
   *
   * Each translation is saved as the Owner of its job, as if that user had
   * clicked "Save as completed": the TMGMT revision patch sets the node and
   * revision author from the current user. Items whose job owner is missing
   * or anonymous are skipped.
   *
   * @param array $options
   *   Command options.
   *
   * @command bebbo:accept-openai-ws-sm
   * @option execute Really accept and publish. Without it, only lists items.
   * @usage drush -l bebbopacific.app bebbo:accept-openai-ws-sm
   *   Dry run: list the job items that would be accepted.
   * @usage drush -l bebbopacific.app bebbo:accept-openai-ws-sm --execute
   *   Accept the job items and publish the translations.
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

    $item_storage = $this->entityTypeManager->getStorage('tmgmt_job_item');
    $node_storage = $this->entityTypeManager->getStorage('node');
    $done = $skipped = $failed = 0;

    foreach (array_chunk($item_ids, self::CHUNK_SIZE) as $chunk) {
      foreach ($item_storage->loadMultiple($chunk) as $item) {
        /** @var \Drupal\tmgmt\JobItemInterface $item */
        $nid = $item->getItemId();
        $label = "item {$item->id()} (job {$item->getJobId()}, node $nid)";

        if (!$node_storage->load($nid)) {
          $this->logger()->warning("SKIP $label: node not found");
          $skipped++;
          continue;
        }
        $owner = $item->getJob()->getOwner();
        if (!$owner || $owner->isAnonymous()) {
          $this->logger()->warning("SKIP $label: job owner missing or anonymous");
          $skipped++;
          continue;
        }
        $label .= " as user {$owner->id()} ({$owner->getAccountName()})";
        if ($dry_run) {
          $this->logger()->notice("WOULD ACCEPT $label, state '" . self::NEW_STATE . "'");
          $done++;
          continue;
        }

        $this->accountSwitcher->switchTo($owner);
        try {
          // Same key the review form sets when "Published" is picked.
          $item->updateData(['#moderation_state'], [self::NEW_STATE], TRUE);
          $accepted = $item->acceptTranslation();
        }
        finally {
          $this->accountSwitcher->switchBack();
        }
        if ($accepted) {
          $this->logger()->notice("ACCEPTED $label");
          $done++;
        }
        else {
          $this->logger()->error("FAILED $label: see the job item's messages");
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

}
