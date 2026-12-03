<?php

namespace SagipAlert\Services;

interface SmsProvider
{
    public function send(string $phone, string $message): array;
}
