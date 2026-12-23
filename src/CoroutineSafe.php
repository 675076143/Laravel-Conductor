<?php

namespace Robin6750\LaravelConductor;

/**
 * Explicit opt-in for an independently reserved job on the experimental I/O worker.
 * The handler and all middleware must avoid shared mutable state across suspension.
 */
interface CoroutineSafe
{
}
