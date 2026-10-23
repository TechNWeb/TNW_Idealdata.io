<?php

namespace TNW\Idealdata\Model;

use TNW\Idealdata\Api\Data\OrderStatusInterface;

class OrderStatus implements OrderStatusInterface
{
    /**
     * @var string
     */
    private $status;

    /**
     * @var string
     */
    private $label;

    /**
     * @var string
     */
    private $state;

    public function __construct(
        string $status,
        string $label,
        string $state
    ) {
        $this->status = $status;
        $this->label = $label;
        $this->state = $state;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getState(): string
    {
        return $this->state;
    }
}
