<?php

namespace Robin6750\LaravelConductor;

/** Only allowlisted keys are copied to queue payloads. */
interface ObservationMetadata
{
    public function observationMetadata(): array;
}
