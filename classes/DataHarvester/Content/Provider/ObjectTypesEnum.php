<?php

namespace AiConnect\DataHarvester;

/**
 * The object types the harvester walks.
 *
 * This is also what the orphan sweep measures against: an indexed object whose type is no longer
 * listed here is removed from the collection on the next run. Adding a case therefore means new
 * objects get indexed; removing one means the existing ones get cleaned out.
 */
enum ObjectType: string
{
    case ROOT = 'root';
    case CATEGORY = 'cat';
    case COURSE = 'crs';
    case GROUP = 'grp';
    case FOLDER = 'fold';
    case CONTENT_PAGE = 'copa';
    case WIKI = 'wiki';
    case GLOSSARY = 'glo';
    case WEB_LINK = 'webr';
    case SESSION = 'sess';
    case BLOG = 'blog';
    case LEARNING_SEQUENCE = 'lso';
    case FORUM = 'frm';
    case DATA_COLLECTION = 'dcl';
    case EXERCISE = 'exc';
    case BOOKING_POOL = 'book';
    case STUDY_PROGRAMME = 'prg';
    case POLL = 'poll';
    case SURVEY = 'svy';
    case TEST = 'tst';
    case QUESTION_POOL = 'qpl';
    case CHATROOM = 'chtr';
    case SCORM = 'sahs';
    case LEARNING_MODULE = 'lm';
    case FILE = 'file';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
