<?php

namespace Drupal\cfc_pages\Controller;

use Drupal\cfc_content\ContentRepository;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds the public "Search" page — the navbar's search button lands here
 * with the typed text in "q", and results span News, Production and Space
 * content.
 */
class SearchController extends ControllerBase {

  public function __construct(
    protected ContentRepository $contentRepository,
    protected RequestStack $cfcRequestStack,
    protected ThemeExtensionList $themeExtensionList,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('cfc_content.repository'),
      $container->get('request_stack'),
      $container->get('extension.list.theme'),
    );
  }

  /**
   * Builds the Search results page render array.
   */
  public function build(): array {
    $query = trim((string) $this->cfcRequestStack->getCurrentRequest()->query->get('q', ''));
    $theme_path = $this->themeExtensionList->getPath('cfc_media_hub');

    return [
      '#type' => 'component',
      '#component' => 'cfc_media_hub:search-results',
      '#props' => [
        'query' => $query,
        'results' => $query !== '' ? $this->contentRepository->search($query) : [],
        'logo_url' => base_path() . $theme_path . '/images/logo.png',
        'home_url' => Url::fromRoute('<front>')->toString(),
      ],
      '#cache' => [
        'contexts' => ['url.query_args:q'],
        'tags' => ['node_list:news_item', 'node_list:production', 'node_list:space'],
      ],
    ];
  }

}
