<?php

namespace Drupal\pb_strings\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Drupal\taxonomy\VocabularyInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Confirms and deletes the terms selected on the taxonomy overview page.
 */
class BulkDeleteForm extends ConfirmFormBase {

  /**
   * The vocabulary the terms belong to.
   *
   * @var \Drupal\taxonomy\VocabularyInterface|null
   */
  protected ?VocabularyInterface $vocabulary = NULL;

  /**
   * The selected terms the current user may delete, keyed by term ID.
   *
   * @var \Drupal\taxonomy\TermInterface[]
   */
  protected array $terms = [];

  /**
   * The overview search text to return to.
   *
   * @var string
   */
  protected string $search = '';

  /**
   * The tempstore key of the selection shown on this page.
   *
   * @var string
   */
  protected string $tempStoreKey = '';

  /**
   * Constructs a BulkDeleteForm.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $tempStoreFactory
   *   The private tempstore factory.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PrivateTempStoreFactory $tempStoreFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('tempstore.private'),
    );
  }

  /**
   * Access check: Strings or Keywords, with core delete permission.
   */
  public function access(VocabularyInterface $taxonomy_vocabulary, AccountInterface $account): AccessResultInterface {
    if (!in_array($taxonomy_vocabulary->id(), _pb_strings_overview_vocabularies(), TRUE)) {
      return AccessResult::forbidden()->addCacheableDependency($taxonomy_vocabulary);
    }
    return AccessResult::allowedIfHasPermissions($account, [
      'administer taxonomy',
      'delete terms in ' . $taxonomy_vocabulary->id(),
    ], 'OR');
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'pb_strings_bulk_delete_form';
  }

  /**
   * {@inheritdoc}
   *
   * @return array|\Symfony\Component\HttpFoundation\RedirectResponse
   *   The form, or a redirect to the overview when nothing is selected.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?VocabularyInterface $taxonomy_vocabulary = NULL) {
    $this->vocabulary = $taxonomy_vocabulary;
    $selection = (string) $this->getRequest()->query->get('selection', '');
    $data = [];
    if (preg_match('/^[0-9a-f-]{36}$/', $selection)) {
      $this->tempStoreKey = $taxonomy_vocabulary->id() . ':' . $selection;
      $data = $this->tempStoreFactory->get('pb_strings_bulk_delete')->get($this->tempStoreKey) ?? [];
    }
    $this->search = (string) ($data['search'] ?? '');

    $this->terms = [];
    $tids = $data['tids'] ?? [];
    if ($tids) {
      foreach ($this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple($tids) as $tid => $term) {
        if ($term->bundle() === $taxonomy_vocabulary->id() && $term->access('delete')) {
          $this->terms[$tid] = $term;
        }
      }
    }

    if (!$this->terms) {
      $this->messenger()->addWarning($this->t('No terms selected to delete.'));
      return new RedirectResponse($this->getCancelUrl()->setAbsolute()->toString());
    }

    $form['terms'] = [
      '#theme' => 'item_list',
      '#items' => array_map(static fn ($term) => $term->label(), $this->terms),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->formatPlural(
      count($this->terms),
      'Are you sure you want to delete this term from %vocabulary?',
      'Are you sure you want to delete these @count terms from %vocabulary?',
      ['%vocabulary' => $this->vocabulary?->label()]
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('All translations of these terms are deleted as well. This action cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute(
      'entity.taxonomy_vocabulary.overview_form',
      ['taxonomy_vocabulary' => $this->vocabulary->id()],
      $this->search !== '' ? ['query' => ['search' => $this->search]] : []
    );
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $vid = $this->vocabulary->id();
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Deleting terms'))
      ->setFinishCallback('_pb_strings_bulk_delete_batch_finished');
    foreach (array_chunk(array_keys($this->terms), 50) as $chunk) {
      $batch->addOperation('_pb_strings_bulk_delete_batch_operation', [$vid, $chunk]);
    }
    batch_set($batch->toArray());

    $form_state->setRedirectUrl($this->getCancelUrl());
    $this->tempStoreFactory->get('pb_strings_bulk_delete')->delete($this->tempStoreKey);
  }

}
