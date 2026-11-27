<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * One result of the post-clone check.
 */
final class Finding {

  /**
   * Constructs a Finding.
   *
   * @param string $id
   *   A stable machine ID, such as "mail.reroute_without_address", for
   *   scripts that read the JSON output.
   * @param \Drupal\environment_guard\Check\Severity $severity
   *   The severity.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   A short title.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   What it means and what to do.
   * @param string $check
   *   The ID of the check that produced it; set by the runner.
   */
  public function __construct(
    public readonly string $id,
    public readonly Severity $severity,
    public readonly TranslatableMarkup $title,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly string $check = '',
  ) {}

  /**
   * Returns a copy attributed to a check.
   */
  public function withCheck(string $check): self {
    return new self($this->id, $this->severity, $this->title, $this->description, $check);
  }

  /**
   * A plain-text representation for the command line and JSON.
   *
   * @return array{id: string, check: string, severity: string, title: string, description: string}
   *   The finding.
   */
  public function toArray(): array {
    return [
      'id' => $this->id,
      'check' => $this->check,
      'severity' => $this->severity->value,
      'title' => PlainTextOutput::renderFromHtml((string) $this->title),
      'description' => $this->description ? PlainTextOutput::renderFromHtml((string) $this->description) : '',
    ];
  }

}
