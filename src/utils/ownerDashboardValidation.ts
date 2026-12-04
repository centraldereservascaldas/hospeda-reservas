import type {
  OwnerAccessRequest,
  OwnerAccessStatus,
  OwnerDashboardData,
  StaysOwnerSummary,
} from '../services/ownerApi';
import { isFiniteNumber, isIsoDate, isRecord } from './apiValidation';

const isNonNegativeNumber = (value: unknown): value is number =>
  isFiniteNumber(value) && value >= 0;

export const isOwnerAccessStatus = (value: unknown): value is OwnerAccessStatus =>
  value === 'none' ||
  value === 'pending' ||
  value === 'approved' ||
  value === 'suspended' ||
  value === 'rejected';

export const isOwnerAccessRequest = (value: unknown): value is OwnerAccessRequest =>
  isRecord(value) &&
  typeof value.userId === 'string' &&
  value.userId.trim() !== '' &&
  typeof value.fullName === 'string' &&
  value.fullName.trim() !== '' &&
  typeof value.email === 'string' &&
  value.email.trim() !== '' &&
  typeof value.requestedAt === 'string' &&
  value.requestedAt.trim() !== '';

export const isStaysOwnerSummary = (value: unknown): value is StaysOwnerSummary =>
  isRecord(value) &&
  typeof value.id === 'string' &&
  value.id.trim() !== '' &&
  typeof value.name === 'string' &&
  value.name.trim() !== '' &&
  (value.propertyCount === undefined ||
    (isNonNegativeNumber(value.propertyCount) && Number.isInteger(value.propertyCount)));

const getNightsBetween = (checkIn: string, checkOut: string): number =>
  (Date.parse(`${checkOut}T00:00:00Z`) - Date.parse(`${checkIn}T00:00:00Z`)) / 86_400_000;

const isOwnerProperty = (value: unknown): boolean =>
  isRecord(value) &&
  typeof value.staysListingId === 'string' &&
  typeof value.title === 'string' &&
  typeof value.image === 'string' &&
  isFiniteNumber(value.debit) &&
  isFiniteNumber(value.credit);

const isOwnerReservation = (value: unknown): boolean =>
  isRecord(value) &&
  typeof value.id === 'string' &&
  typeof value.code === 'string' &&
  typeof value.listingId === 'string' &&
  typeof value.propertyTitle === 'string' &&
  typeof value.propertyImage === 'string' &&
  typeof value.guestName === 'string' &&
  isIsoDate(value.checkIn) &&
  isIsoDate(value.checkOut) &&
  value.checkOut > value.checkIn &&
  value.nights === getNightsBetween(value.checkIn, value.checkOut) &&
  (value.paymentStatus === 'paid' ||
    value.paymentStatus === 'partial' ||
    value.paymentStatus === 'unpaid' ||
    value.paymentStatus === 'unknown') &&
  (value.status === 'confirmed' ||
    value.status === 'cancelled' ||
    value.status === 'blocked' ||
    value.status === 'other') &&
  isFiniteNumber(value.total) &&
  typeof value.currency === 'string' &&
  isFiniteNumber(value.nights) &&
  Number.isInteger(value.nights) &&
  value.nights >= 1;

const isOwnerAccountingEntry = (value: unknown): boolean =>
  isRecord(value) &&
  typeof value.id === 'string' &&
  isIsoDate(value.date) &&
  typeof value.listingId === 'string' &&
  typeof value.propertyTitle === 'string' &&
  (value.reservationId === null || typeof value.reservationId === 'string') &&
  (value.reservationCode === null || typeof value.reservationCode === 'string') &&
  typeof value.description === 'string' &&
  (value.publicNote === null || typeof value.publicNote === 'string') &&
  (value.type === 'debit' || value.type === 'credit') &&
  typeof value.status === 'string' &&
  isFiniteNumber(value.amount);

export function isOwnerDashboardData(value: unknown): value is OwnerDashboardData {
  return (
    isRecord(value) &&
    isRecord(value.period) &&
    isIsoDate(value.period.from) &&
    isIsoDate(value.period.to) &&
    value.period.to >= value.period.from &&
    typeof value.ownerName === 'string' &&
    isRecord(value.totals) &&
    isFiniteNumber(value.totals.debit) &&
    isFiniteNumber(value.totals.credit) &&
    Array.isArray(value.properties) &&
    value.properties.every(isOwnerProperty) &&
    Array.isArray(value.reservations) &&
    value.reservations.every(isOwnerReservation) &&
    Array.isArray(value.entries) &&
    value.entries.every(isOwnerAccountingEntry)
  );
}
