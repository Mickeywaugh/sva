<?php

namespace App\Message;

class ScheduleMsg
{
  private string $transport;
  private string|int $id;
  private array $props;

  public function __construct(string $transport = "schedule", string $id = "", array $props = [])
  {
    $this->transport = $transport;
    $this->id = $id;
    $this->props = $props;
  }

  public function getTransport(): string
  {
    return $this->transport;
  }

  public function getId(): string|int
  {
    return $this->id;
  }

  public function getProps(): array
  {
    return $this->props;
  }
}
