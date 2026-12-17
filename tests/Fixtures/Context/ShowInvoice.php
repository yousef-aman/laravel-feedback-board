<?php

namespace YousefAman\FeedbackBoard\Tests\Fixtures\Context;

class ShowInvoice
{
    public function __invoke(): string
    {
        return 'invoice';
    }
}
