<?php

namespace App\Models;

/**
 * What commitments used to be. Only here so activity lines written before
 * the change (their subject_type can't be rewritten: the log is append-only)
 * still find their record. Use Commitment.
 */
class RecurringTemplate extends Commitment {}
